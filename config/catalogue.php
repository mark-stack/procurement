<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Sizes a customer's list asks for that the catalogue does not hold
    |--------------------------------------------------------------------------
    |
    | When an upload names a section the catalogue has no row for, and the size passes
    | StandardSectionCheck, the missing rows are added and the upload imports against them at once.
    | They are live to every business but marked as proposed and not reviewed, and stay so until an
    | admin signs them off.
    |
    | OFF until the admin is told about them. A proposal nobody is notified of is a catalogue row
    | nobody checks, which is the one thing this is not supposed to be.
    |
    */

    'proposals' => [
        'enabled' => (bool) env('CATALOGUE_PROPOSALS_ENABLED', false),

        //Ceilings on rows added (a size is one row per stock length). 0 turns a ceiling off.
        'max_rows_per_project' => (int) env('CATALOGUE_PROPOSALS_MAX_PER_PROJECT', 30),
        'max_rows_per_day' => (int) env('CATALOGUE_PROPOSALS_MAX_PER_DAY', 90),
        //One business's share of the day's ceiling, so it cannot use the whole platform's allowance
        'max_rows_per_business_per_day' => (int) env('CATALOGUE_PROPOSALS_MAX_PER_BUSINESS_DAY', 30),
    ],

    'review' => [
        //Days after which the periodic catalogue review is overdue (a quarter)
        'interval_days' => (int) env('CATALOGUE_REVIEW_INTERVAL_DAYS', 92),
        //Refuse to let an admin approve a proposed row they changed themselves
        'separate_editor' => (bool) env('CATALOGUE_REVIEW_SEPARATE_EDITOR', false),
    ],

];
