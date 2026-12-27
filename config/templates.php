<?php

/*
 * Import templates: the records that say how a customer's bill of materials is read.
 *
 * A template used to be something only we could write. An upload that matched none of them told the
 * customer to email the file to support, and somebody here read it, filled in the templates form and
 * pressed Activate - which is why a new signup sat on an onboarding page for up to two business days
 * before it could import anything at all.
 *
 * It now writes its own. An upload that matches nothing is described by App\Services\
 * TemplateProposalService, the proposal is run through the real importer by App\Services\
 * TemplateTestService, and if every check that would stop an admin saving it passes, the template is
 * recorded and the file imports. The settings here bound that: how often one upload may spend money
 * at Anthropic, and how long a failed attempt's copy of a customer's spreadsheet is kept.
 */
return [

    /*
    |--------------------------------------------------------------------------
    | Reading an upload
    |--------------------------------------------------------------------------
    */

    'import' => [

        /*
         * The most rows one material list may have, below its last non-blank row. A bill of
         * materials is hundreds of lines; this is a ceiling for the file that is not one, so it
         * is refused with a number rather than run out of memory halfway through. 0 turns it off.
         */
        'max_rows' => (int) env('IMPORT_MAX_ROWS', 5000),

        /*
         * The most cells (declared rows x columns) one sheet may hold, checked from its header before
         * anything is loaded. Memory follows this, not the file's size: a 2MB .xlsx is compressed.
         * 0 turns it off.
         */
        'max_cells' => (int) env('IMPORT_MAX_CELLS', 500000),

        /*
         * The most columns one sheet may use, enforced while the cells are read rather than from
         * the header, which a crafted file can lie about. A bill of materials is a dozen columns.
         */
        'max_columns' => (int) env('IMPORT_MAX_COLUMNS', 150),

        /*
         * The most a workbook may expand to once unzipped, in megabytes. An .xlsx is a zip, and two
         * megabytes of it can claim gigabytes. 0 turns it off.
         */
        'max_uncompressed_mb' => (int) env('IMPORT_MAX_UNCOMPRESSED_MB', 150),

        /*
         * What a line may ask for before it is flagged as probably a typo. Still imported - these
         * are warnings, not refusals - but listed on the project so a stray extra zero is seen
         * before the steel is ordered. 0 turns a check off.
         */
        'max_plausible_quantity' => (int) env('IMPORT_MAX_PLAUSIBLE_QUANTITY', 10000),
        'max_plausible_length_mm' => (int) env('IMPORT_MAX_PLAUSIBLE_LENGTH_MM', 30000),

        //Past this no length is steel anybody could cut (mm): refused and listed rather than warned about. 0 turns it off
        'max_possible_length_mm' => (int) env('IMPORT_MAX_POSSIBLE_LENGTH_MM', 100000),

        //A length that came from a bare figure and works out shorter than this (mm) is flagged. 0 turns it off
        'min_plausible_length_mm' => (int) env('IMPORT_MIN_PLAUSIBLE_LENGTH_MM', 100),

        //Share of a table's lines with no quantity above which the quantity column is flagged (3 or more lines). 0 turns it off
        'blank_quantity_share' => (float) env('IMPORT_BLANK_QUANTITY_SHARE', 0.3),

        //Upload requests one business may make an hour, across both upload routes
        'uploads_per_hour' => (int) env('IMPORT_UPLOADS_PER_HOUR', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Learning a template from an upload that matches nothing
    |--------------------------------------------------------------------------
    */

    'learning' => [

        /*
         * Files in one upload that may each be sent for a template to be written. The ones past this
         * are asked to be uploaded on their own: learning is two model calls and an extraction per
         * file, inside the request the customer is waiting on. 0 refuses all of them.
         */
        'max_files_per_upload' => (int) env('TEMPLATE_LEARNING_MAX_FILES_PER_UPLOAD', 2),

        /*
         * The whole feature's off switch.
         *
         * False puts the customer back on the old message - that we have been sent the file and are
         * on it - without asking Anthropic anything. The attempt is still recorded, so a business
         * uploading formats we cannot read is still visible from the admin side; it just is not read
         * automatically. Here so that a bad month at the API, or a customer whose sheets keep
         * producing wrong templates, can be dealt with without a deploy.
         */
        'enabled' => (bool) env('TEMPLATE_LEARNING_ENABLED', true),

        /*
         * How many attempts one business may make per hour.
         *
         * Each attempt is two Anthropic calls and a full extraction, and the thing that triggers it is
         * a customer pressing upload - so without a ceiling, somebody retrying the same unreadable
         * file twenty times is twenty times the cost for the same answer. Successes count too: a
         * business that has legitimately just taught us four formats in an hour is also the shape of
         * a business about to teach us four wrong ones.
         *
         * Over the ceiling the upload is refused the way an unreadable one is, and the attempt is
         * recorded as THROTTLED so that the retrying is visible rather than silently absorbed. A
         * THROTTLED row does not itself count towards the hour: nothing was read and nothing was
         * asked of Anthropic, and counting them meant a customer retrying pushed their own window
         * forward with every press of the button.
         */
        'hourly_limit' => (int) env('TEMPLATE_LEARNING_HOURLY_LIMIT', 15),

        /*
         * Days a failed attempt's copy of the customer's spreadsheet is kept.
         *
         * It is held for one reason: so an admin can reproduce the failure and finish the template
         * by hand. That reason expires - an attempt nobody has picked up in a month is not about to
         * be picked up, and the file is a customer's project data. The row survives the deletion and
         * still says what went wrong; only the spreadsheet goes. See templates:prune-samples.
         */
        'sample_retention_days' => (int) env('TEMPLATE_LEARNING_SAMPLE_RETENTION_DAYS', 30),
    ],

];
