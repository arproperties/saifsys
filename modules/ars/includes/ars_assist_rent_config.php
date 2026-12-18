<?php
/**
 * ARS Assist - monthly rent negotiation: the two units offered and how far the price may move.
 * EDIT THIS FILE (and upload it) to change units or prices. Nothing here is ever sent to the visitor except
 * the asking prices; the lowest price ("floor") stays on the server.
 *
 * 'unit'      unit number as in saifsys (re_units.unit_number) - the building and size are read from there
 * 'label'     how the bot names it
 * 'balcony'   true / false, shown to the visitor
 * 'asking'    monthly rent the bot starts with (AED), for a 12-month contract
 * 'floor'     not used any more: the final price is the asking rent minus the steps below
 */
return [
    'assistant_name' => 'Ayla',
    // The number to give when the assistant cannot help. Empty = the ARS brand phone from ARS settings, else just "our reception team".
    'reception_phone' => '',
    'units' => [
        // PLACEHOLDERS for local testing: set the real unit numbers, prices and floors before putting this on live.
        ['key' => 'balcony', 'unit' => '308', 'label' => '1 bedroom with balcony', 'balcony' => true, 'asking' => 8000, 'floor' => 7300],
        ['key' => 'nobalcony', 'unit' => '115', 'label' => '1 bedroom without balcony', 'balcony' => false, 'asking' => 7500, 'floor' => 6900],
    ],
    // A contract of 1 to 11 months costs this much more per month than a 12-month one.
    'short_term_extra_percent' => 3,
    // How far each counter-offer drops (AED). The rent set on the leads page is the opening price.
    // By the month: first counter -100, then a further -50, which is final. Per month.
    'month_steps' => [100, 50],
    // By the night: first counter -50, then a further -20, which is final. Per night.
    'night_steps' => [50, 20],
    // Most requests one visitor session may make (stops scripts hammering the page).
    'max_actions_per_session' => 60,
];
