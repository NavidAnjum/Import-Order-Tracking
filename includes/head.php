<?php
if (!function_exists('iot_format_month_abbr')) {
    function iot_format_month_abbr($monthNumber) {
        static $months = [
            '01' => 'Jan',
            '02' => 'Feb',
            '03' => 'Mar',
            '04' => 'Apr',
            '05' => 'May',
            '06' => 'Jun',
            '07' => 'Jul',
            '08' => 'Aug',
            '09' => 'Sep',
            '10' => 'Oct',
            '11' => 'Nov',
            '12' => 'Dec',
        ];

        return $months[$monthNumber] ?? null;
    }
}

if (!function_exists('iot_normalize_rendered_dates')) {
    function iot_normalize_rendered_dates($html) {
        $html = preg_replace_callback(
            '/\b(\d{2})-(\d{2})-(\d{4})\b/',
            static function ($matches) {
                $month = iot_format_month_abbr($matches[2]);
                return $month ? ($matches[1] . '-' . $month . '-' . $matches[3]) : $matches[0];
            },
            $html
        );

        $html = preg_replace_callback(
            '/\b(\d{2})\s+(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)\s+(\d{4})\b/i',
            static function ($matches) {
                return $matches[1] . '-' . ucfirst(strtolower($matches[2])) . '-' . $matches[3];
            },
            $html
        );

        return $html;
    }
}

if (!defined('IOT_DATE_OUTPUT_BUFFER_STARTED')) {
    define('IOT_DATE_OUTPUT_BUFFER_STARTED', true);
    ob_start('iot_normalize_rendered_dates');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Step 1: Requisition - Import Order Tracking</title>
    <link rel="stylesheet" href="/import_order_tracking/style.css">
    <style>
        .iot-date-field {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .iot-date-source {
            position: absolute;
            width: 1px;
            height: 1px;
            opacity: 0;
            pointer-events: none;
        }

        .iot-date-proxy {
            flex: 1 1 auto;
            min-width: 0;
        }

        .iot-date-trigger {
            flex: 0 0 auto;
            border: 1px solid #cfd6df;
            background: #f8fafc;
            color: #2c3e50;
            border-radius: 6px;
            min-width: 42px;
            height: 40px;
            cursor: pointer;
            font-size: 16px;
            line-height: 1;
        }

        .iot-date-trigger:hover {
            background: #eef4fb;
        }

        .iot-date-trigger:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }

    </style>
</head>
<body>

<div class="app-container">
