<?php
/**
 * Live Market & Weather Rates Helper
 * Fetches Weather (Open-Meteo), USD/INR (Frankfurter / ExchangeRate-API),
 * Gold & Silver (Gold-API / MetalCharts), and Petrol/Diesel (API Mitra optional or Admin fallback)
 * with file-based caching so page loads stay fast.
 */

if (!function_exists('live_rates_http_get')) {
    /**
     * Perform a lightweight HTTP GET request with short timeout.
     */
    function live_rates_http_get($url, $headers = [], $timeout = 3)
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_USERAGENT => 'NewsPortalLiveTicker/1.0',
            ];
            if (!empty($headers)) {
                $opts[CURLOPT_HTTPHEADER] = $headers;
            }
            curl_setopt_array($ch, $opts);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code >= 200 && $code < 300 && !empty($body)) {
                return json_decode($body, true);
            }
            return null;
        }

        $ctx = stream_context_create([
            'http' => [
                'timeout' => $timeout,
                'header' => implode("\r\n", array_merge(['User-Agent: NewsPortalLiveTicker/1.0'], $headers))
            ]
        ]);
        $body = @file_get_contents($url, false, $ctx);
        return $body ? json_decode($body, true) : null;
    }
}

if (!function_exists('live_rates_weather_label')) {
    /**
     * Map WMO weather code to an emoji and short condition label.
     */
    function live_rates_weather_label($code)
    {
        $code = (int)$code;
        if ($code === 0) return ['☀️', 'Clear'];
        if (in_array($code, [1, 2])) return ['⛅', 'Partly Cloudy'];
        if ($code === 3) return ['☁️', 'Cloudy'];
        if (in_array($code, [45, 48])) return ['🌫️', 'Foggy'];
        if (in_array($code, [51, 53, 55, 56, 57])) return ['🌦️', 'Drizzle'];
        if (in_array($code, [61, 63, 65, 66, 67, 80, 81, 82])) return ['🌧️', 'Rain'];
        if (in_array($code, [71, 73, 75, 77, 85, 86])) return ['❄️', 'Snow'];
        if (in_array($code, [95, 96, 99])) return ['⛈️', 'Storm'];
        return ['🌤️', 'Weather'];
    }
}

if (!function_exists('live_rates_aqi_meta')) {
    /**
     * Map US AQI value to a short label and display color.
     */
    function live_rates_aqi_meta($aqi)
    {
        $aqi = (int)$aqi;
        if ($aqi <= 50) return ['Good', '#4ade80'];
        if ($aqi <= 100) return ['Moderate', '#facc15'];
        if ($aqi <= 150) return ['Poor', '#fb923c'];
        if ($aqi <= 200) return ['Unhealthy', '#f87171'];
        if ($aqi <= 300) return ['Very Poor', '#c084fc'];
        return ['Severe', '#ef4444'];
    }
}

if (!function_exists('get_live_portal_rates')) {
    /**
     * Get cached live rates for Weather, AQI, USD/INR, Gold, Silver, Petrol & Diesel.
     * Cache TTL: 1800 seconds (30 minutes).
     */
    function get_live_portal_rates($force_refresh = false)
    {
        $cache_dir = dirname(__DIR__) . '/cache';
        $cache_file = $cache_dir . '/live_rates.json';
        $ttl = 1800; // 30 minutes

        if (!$force_refresh && file_exists($cache_file)) {
            $cached = json_decode(@file_get_contents($cache_file), true);
            if (is_array($cached) && isset($cached['updated_at']) && array_key_exists('aqi', $cached) && (time() - (int)$cached['updated_at']) < $ttl) {
                return $cached;
            }
        }

        $city = trim(get_setting('live_ticker_city', 'New Delhi')) ?: 'New Delhi';
        $lat = trim(get_setting('live_ticker_lat', '28.6139')) ?: '28.6139';
        $lon = trim(get_setting('live_ticker_lon', '77.2090')) ?: '77.2090';
        $apimitra_key = trim(get_setting('apimitra_api_key', ''));

        $result = [
            'city' => $city,
            'weather' => null,
            'aqi' => null,
            'usd_inr' => null,
            'gold_24k_10g' => null,
            'silver_1kg' => null,
            'petrol' => trim(get_setting('live_petrol_price', '94.77')),
            'diesel' => trim(get_setting('live_diesel_price', '87.67')),
            'updated_at' => time(),
        ];

        // 1. Weather (API Mitra if key provided, otherwise Open-Meteo free no-key)
        if (!empty($apimitra_key)) {
            $am_w = live_rates_http_get(
                'https://api.apimitra.in/weather?city=' . urlencode($city),
                ['x-api-key: ' . $apimitra_key]
            );
            if (isset($am_w['temperature']['value'])) {
                [$icon, $cond] = live_rates_weather_label($am_w['condition']['code'] ?? 0);
                $result['weather'] = [
                    'temp' => round((float)$am_w['temperature']['value'], 1),
                    'icon' => $icon,
                    'condition' => $am_w['condition']['description'] ?? $cond,
                ];
            }
        }
        if ($result['weather'] === null) {
            $w_url = "https://api.open-meteo.com/v1/forecast?latitude=" . urlencode($lat) . "&longitude=" . urlencode($lon) . "&current_weather=true";
            $w_data = live_rates_http_get($w_url);
            if (isset($w_data['current_weather']['temperature'])) {
                [$icon, $cond] = live_rates_weather_label($w_data['current_weather']['weathercode'] ?? 0);
                $result['weather'] = [
                    'temp' => round((float)$w_data['current_weather']['temperature'], 1),
                    'icon' => $icon,
                    'condition' => $cond,
                ];
            }
        }

        // 1b. AQI (API Mitra if key provided, with Open-Meteo Air Quality fallback)
        $aqi_val = null;
        if (!empty($apimitra_key)) {
            $am_aqi = live_rates_http_get(
                'https://api.apimitra.in/aqi?city=' . urlencode($city),
                ['x-api-key: ' . $apimitra_key]
            );
            if (isset($am_aqi['aqi']) && is_numeric($am_aqi['aqi'])) {
                $aqi_val = (int)$am_aqi['aqi'];
            } elseif (isset($am_aqi['data']['aqi']) && is_numeric($am_aqi['data']['aqi'])) {
                $aqi_val = (int)$am_aqi['data']['aqi'];
            }
        }
        if ($aqi_val === null) {
            $aqi_url = "https://air-quality-api.open-meteo.com/v1/air-quality?latitude=" . urlencode($lat) . "&longitude=" . urlencode($lon) . "&current=us_aqi";
            $aqi_data = live_rates_http_get($aqi_url);
            if (isset($aqi_data['current']['us_aqi']) && is_numeric($aqi_data['current']['us_aqi'])) {
                $aqi_val = (int)round((float)$aqi_data['current']['us_aqi']);
            }
        }
        if ($aqi_val !== null) {
            [$aqi_label, $aqi_color] = live_rates_aqi_meta($aqi_val);
            $result['aqi'] = [
                'value' => $aqi_val,
                'label' => $aqi_label,
                'color' => $aqi_color,
            ];
        }

        // 2. USD to INR via Frankfurter API (Free, no key) with ExchangeRate-API fallback
        $usd_inr = null;
        $fx_data = live_rates_http_get('https://api.frankfurter.app/latest?from=USD&to=INR');
        if (isset($fx_data['rates']['INR']) && is_numeric($fx_data['rates']['INR'])) {
            $usd_inr = (float)$fx_data['rates']['INR'];
        } else {
            $er_data = live_rates_http_get('https://open.er-api.com/v6/latest/USD');
            if (isset($er_data['rates']['INR']) && is_numeric($er_data['rates']['INR'])) {
                $usd_inr = (float)$er_data['rates']['INR'];
            }
        }
        if ($usd_inr !== null) {
            $result['usd_inr'] = number_format($usd_inr, 2, '.', '');
        }

        // 3. Gold & Silver Spot (Free, no key via Gold-API.com, MetalCharts fallback for Gold)
        $xau_usd = null;
        $xag_usd = null;

        $gold_data = live_rates_http_get('https://api.gold-api.com/price/XAU');
        if (isset($gold_data['price']) && is_numeric($gold_data['price'])) {
            $xau_usd = (float)$gold_data['price'];
        } else {
            $mc_data = live_rates_http_get('https://api.metalcharts.org/v1/gold');
            if (isset($mc_data['price']) && is_numeric($mc_data['price'])) {
                $xau_usd = (float)$mc_data['price'];
            }
        }

        $silver_data = live_rates_http_get('https://api.gold-api.com/price/XAG');
        if (isset($silver_data['price']) && is_numeric($silver_data['price'])) {
            $xag_usd = (float)$silver_data['price'];
        }

        // Convert Troy Ounce USD -> INR (1 troy oz = 31.1034768 grams)
        $effective_usd = $usd_inr ?? 85.0;
        if ($xau_usd !== null) {
            $gold_10g = ($xau_usd / 31.1034768) * 10 * $effective_usd;
            $result['gold_24k_10g'] = number_format(round($gold_10g), 0, '.', ',');
        }
        if ($xag_usd !== null) {
            $silver_1kg = ($xag_usd / 31.1034768) * 1000 * $effective_usd;
            $result['silver_1kg'] = number_format(round($silver_1kg), 0, '.', ',');
        }

        // 4. Optional API Mitra for Indian City Petrol/Diesel & Local Commodities (if free key provided)
        if (!empty($apimitra_key)) {
            $fuel_data = live_rates_http_get(
                'https://api.apimitra.in/fuel?city=' . urlencode($city),
                ['x-api-key: ' . $apimitra_key]
            );
            if (is_array($fuel_data)) {
                $petrol_val = $fuel_data['petrol'] ?? ($fuel_data['data']['petrol'] ?? ($fuel_data[0]['petrol'] ?? null));
                $diesel_val = $fuel_data['diesel'] ?? ($fuel_data['data']['diesel'] ?? ($fuel_data[0]['diesel'] ?? null));
                if (!empty($petrol_val)) {
                    $result['petrol'] = preg_replace('/[^0-9.]/', '', (string)$petrol_val);
                }
                if (!empty($diesel_val)) {
                    $result['diesel'] = preg_replace('/[^0-9.]/', '', (string)$diesel_val);
                }
            }
        }

        // Fallback to stale cache values for any API that temporarily failed
        if (file_exists($cache_file)) {
            $old = json_decode(@file_get_contents($cache_file), true);
            if (is_array($old)) {
                foreach (['weather', 'aqi', 'usd_inr', 'gold_24k_10g', 'silver_1kg'] as $key) {
                    if ($result[$key] === null && !empty($old[$key])) {
                        $result[$key] = $old[$key];
                    }
                }
            }
        }

        if (!is_dir($cache_dir)) {
            @mkdir($cache_dir, 0755, true);
        }
        @file_put_contents($cache_file, json_encode($result, JSON_UNESCAPED_UNICODE));

        return $result;
    }
}
