<?php

namespace App\Pricing\Retail\Crawl;

use RuntimeException;

/**
 * The retailer's site refused an automated reader: a 401, 403 or 429, a
 * bot-check page, or a robots.txt that disallows the page. The crawler
 * stops there. It never retries past a refusal or disguises itself.
 */
final class RetailerBlocked extends RuntimeException {}
