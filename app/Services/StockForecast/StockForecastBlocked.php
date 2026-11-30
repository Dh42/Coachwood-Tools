<?php

namespace App\Services\StockForecast;

use RuntimeException;

/** A Stock Forecast run refused because an input is missing or stale (B.1). The message gives dates and counts only. */
class StockForecastBlocked extends RuntimeException {}
