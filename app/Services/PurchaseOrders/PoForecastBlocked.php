<?php

namespace App\Services\PurchaseOrders;

use RuntimeException;

/**
 * B.1: a PO forecast run refused because its inputs are incomplete (sales
 * days missing from the velocity window, or no inventory at all). Nothing
 * is written. The message gives counts only, never values.
 */
class PoForecastBlocked extends RuntimeException {}
