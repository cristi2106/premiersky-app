<?php

/*
| Client-facing text for the public /sign/{token} pages. To translate, copy
| this file to lang/{locale}/signing.php and set the app locale.
*/

return [
    'page_title' => 'Charter Agreement :reference',
    'brand' => 'Premier Sky',
    'agreement' => 'Charter Agreement',
    'reference' => 'Contract Ref.',
    'intro' => 'Please review your charter agreement below. When you are ready, sign at the bottom of the page.',
    'link_expires' => 'This link expires on :date.',

    'charterer' => 'Charterer',
    'vat' => 'VAT',
    'itinerary' => 'Itinerary',
    'leg' => 'Leg :number',
    'departure' => 'Departure',
    'arrival' => 'Arrival',
    'take_off' => 'Take-off',
    'landing' => 'Arrival',
    'flight_time' => 'Flight time',
    'pax' => 'Passengers',
    'pax_count' => '{1} :count passenger|[2,*] :count passengers',
    'local_time_note' => 'All times are local time at the departure / arrival airport (24-hour clock).',
    'aircraft' => 'Aircraft',
    'aircraft_type' => 'Type',
    'aircraft_category' => 'Category',
    'aircraft_seats' => 'Seats',
    'currency' => 'Currency',
    'price' => 'Price',
    'price_excl_vat' => 'Price excl. VAT',
    'vat_amount' => 'VAT :percentage%',
    'total' => 'Total',
    'vat_not_applicable' => 'VAT not applicable',
    'special_information' => 'Special Information',
    'cancellation_policy' => 'Cancellation Policy',
    'terms' => 'Terms and Conditions',
    'terms_missing' => 'The terms and conditions are included in the PDF version of this agreement.',
    'share' => 'Download',
    'download_unsigned' => 'Download contract PDF',
    'download_signed' => 'Download signed contract',
    'share_signed' => 'Share',
    'share_preparing' => 'Preparing…',
    'share_tap_again' => 'Tap again',
    'share_failed' => 'Could not load the PDF. Check your connection and try again.',

    'sign_heading' => 'Sign the agreement',
    'agree' => 'I have read and agree to the Terms and Conditions',
    'signer_name' => 'Full name of signer',
    'signer_name_placeholder' => 'e.g. Jane Smith',
    'signature' => 'Signature',
    'signature_hint' => 'Draw your signature in the box using your finger or mouse.',
    'clear' => 'Clear',
    'sign_button' => 'Sign contract',
    'signing' => 'Signing…',
    'legal_note' => 'By selecting "Sign contract" you agree that your electronic signature is the legal equivalent of your handwritten signature on this agreement. We record the date, time, IP address and device for verification.',
    'document_id' => 'Document ID',

    'errors' => [
        'agree' => 'Please confirm that you have read and agree to the Terms and Conditions.',
        'name' => 'Please enter the full name of the person signing.',
        'signature' => 'Please draw your signature in the box.',
        'signature_too_large' => 'The signature image is too large. Please clear it and sign again.',
        'heading' => 'Please check the following:',
    ],

    'states' => [
        'signed' => [
            'title' => 'This contract has been signed',
        ],
        // The link after its short post-signing window (config signing.signed_link_minutes).
        'closed' => [
            'title' => 'This link is no longer active',
            'body' => 'Please contact Premier Sky:',
        ],
        'expired' => [
            'title' => 'This link has expired',
            'body' => 'For your security, signing links are only valid for a limited time. Please contact Premier Sky and we will send you a new one.',
        ],
        'cancelled' => [
            'title' => 'This link is no longer valid',
            'body' => 'This signing link has been withdrawn, usually because the agreement was updated. Please use the most recent link from Premier Sky, or contact us.',
        ],
        'invalid' => [
            'title' => 'Link not found',
            'body' => 'We could not find an agreement for this link. Please check that you opened the complete link, or contact Premier Sky.',
        ],
        'too_many' => [
            'title' => 'Please wait a moment',
            'body' => 'Too many attempts were made in a short time. Please wait a minute and try again.',
        ],
    ],

    'contact' => 'Questions? Contact us at :email · :phone',
    'contact_email' => 'office@premiersky.ro',
    'contact_phones' => ['+40 721 974 756', '+40 765 020 533'],
];
