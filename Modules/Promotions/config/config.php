<?php

return [
    'name' => 'Promotions',

    /*
    | Promo ad images (D-162). Each upload is decoded and re-encoded as WebP (EXIF dropped), in two sizes:
    | "large" for tablets and computers, "small" for phones on slow networks.
    */
    'images' => [
        'disk' => env('PROMO_IMAGES_DISK', 'public'),
        'max_kilobytes' => 5120,
        'min_dimension' => 300,
        'max_dimension' => 6000,
        'large' => 1440,
        'small' => 720,
    ],

    // The public feed returns at most this many ads; the app and the store show one at a time.
    'feed_limit' => 5,

    // D-168: the home page banner slider shows at most this many slides.
    'banner_limit' => 10,
];
