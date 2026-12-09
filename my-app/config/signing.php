<?php

return [

    // Where "contract signed" emails go (only sent when a real mailer is configured).
    'notify_email' => env('SIGNING_NOTIFY_EMAIL', 'office@premiersky.ro'),

    // Preset link lifetimes offered in the "Send for signature" dialog, in hours.
    'expiry_presets' => [24, 48, 168],
    'default_expiry_hours' => 168,

    // Bounds for a custom expiry.
    'min_expiry_hours' => 1,
    'max_expiry_days' => 90,

    // After the client signs, the link keeps working for this many minutes
    // and shows only "signed" + the signed PDF download. After that it is
    // permanently closed: contact details only, no contract data, no PDF.
    'signed_link_minutes' => (int) env('SIGNING_SIGNED_LINK_MINUTES', 10),

    // Plain token length (alphanumeric, ~285 bits of entropy at 48).
    'token_length' => 48,

];
