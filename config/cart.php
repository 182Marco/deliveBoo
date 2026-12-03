<?php

// Persistent cart (.claude/plans/PIANO_CARRELLO.md).
return [
    // true (default): the cart lives in the database. false = rollback switch: the /api/cart routes answer 404
    // and the site keeps the cart in localStorage, as before (.claude/plans/PIANO_CARRELLO.md)
    'server' => (bool) env('CART_SERVER', true),

    // cookie holding the anonymous id of a guest (random token; the database keeps only its SHA-256)
    'cookie' => 'foodsy_cart',
    // renewed at every cart request; 400 days is the longest lifetime browsers accept
    'cookie_minutes' => 400 * 24 * 60,

    // portions of one plate, and of the whole cart (same limit as POST /api/orders)
    'max_quantity' => 20,
    'max_portions' => 100,

    // different customised versions of the same plate in one cart (.claude/plans/PIANO_PERSONALIZZAZIONE.md): the plate
    // as on the menu does not count. The dish card shows them in a column on the photo, so the site mirrors it
    // (MAX_VARIANTS in resources/js/utils/plateOptions.js)
    'max_variants' => 3,
];
