<?php

return [
    // The old app's product group dimension that is a product family (spec 7.3: families reuse product_groups).
    'family_dimension' => env('CATALOG_FAMILY_DIMENSION', 'product-line'),
];
