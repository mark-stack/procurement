<?php

/*
 * The only place in this app that talks to Anthropic is App\Services\AnthropicService, and everything that
 * asks it anything is about reading a customer's spreadsheet: the proposal that describes a table, and
 * the review that reads the extracted rows back to check the description was right.
 *
 * This used to say "nothing here is load bearing", and that was true while the only caller was an
 * admin filling in a form more quickly than they could type it. It is not true any more. A customer's
 * upload that matches none of their templates is read here and becomes a template, which is the whole
 * of how a new business sets itself up - see App\Services\TemplateLearningService. With no key, every
 * unrecognised spreadsheet is a failed attempt waiting on one of us, which is the queue the feature
 * was built to empty.
 *
 * It still degrades rather than breaks, and the tests still run with no key: an absent one is a
 * reduced product, never an error, and never a 500 on a customer's upload.
 */
return [

    /*
    |--------------------------------------------------------------------------
    | Credentials and model
    |--------------------------------------------------------------------------
    |
    | Both come from the environment. There is no default key on purpose: a missing key must
    | read as "not configured" rather than as a key that fails at the API.
    |
    */

    'key' => env('ANTHROPIC_API_KEY'),

    'model' => env('ANTHROPIC_MODEL', 'claude-opus-5-5'),

    /*
     * For the calls that answer a narrow question - which row a table carries on at, what a dropped
     * line is - and run on every upload. Writing and reviewing a template stays on the model above.
     * Empty means use that one.
     */
    'light_model' => env('ANTHROPIC_LIGHT_MODEL', 'claude-sonnet-5-5'),

    /*
     * Seconds. An admin is sat in front of the form waiting, so this is a "give up and say so"
     * limit rather than a generous one. A reasoning model on a large sheet can genuinely take
     * half a minute.
     */
    'timeout' => (int) env('ANTHROPIC_TIMEOUT', 120),

    /*
     * The answer is a dozen short fields, so the ceiling exists to bound a runaway rather than
     * to fit the reply. Reasoning models spend this budget on thinking too, hence the headroom.
     */
    'max_output_tokens' => (int) env('ANTHROPIC_MAX_OUTPUT_TOKENS', 16000),

    /*
    |--------------------------------------------------------------------------
    | Suggested readings of lines the importer dropped
    |--------------------------------------------------------------------------
    |
    | After an upload, the lines that were left out because nothing recognised them are sent to be
    | read again, and what comes back is checked against the classifier and the catalogue before
    | it is offered. Nothing it says is imported. Off with ANTHROPIC_RESCUE_ENABLED=false, and off
    | anyway when no key is set.
    |
    */

    'rescue' => [
        'enabled' => (bool) env('ANTHROPIC_RESCUE_ENABLED', true),
        //Seconds. It runs after the response, so this bounds a worker, not a customer
        'timeout' => (int) env('ANTHROPIC_RESCUE_TIMEOUT', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | A second reader of where a table ends
    |--------------------------------------------------------------------------
    |
    | The end-of-table rule is a heuristic. Where lines below the place it stopped still read as
    | steel, a model is shown the rows around the gap and asked whether the table carries on. It
    | only ever answers WHERE: the row it names has to read as a material to the ordinary classifier
    | too, and what is imported from there is read by the template, not by the model.
    | Off with ANTHROPIC_TABLE_END_ENABLED=false, and off anyway when no key is set.
    |
    */

    'table_end' => [
        'enabled' => (bool) env('ANTHROPIC_TABLE_END_ENABLED', true),
        'timeout' => (int) env('ANTHROPIC_TABLE_END_TIMEOUT', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | What may leave this server
    |--------------------------------------------------------------------------
    |
    | A customer's spreadsheet is sent to Anthropic to be read, so the amount of it that goes is
    | capped rather than unbounded: the top-left corner is where a template's heading row and
    | first data row always are, and it is all the parser needs to place the cells.
    |
    | These caps bound the prompt's cost as well as its contents.
    |
    */

    /*
     * Calls one business's uploads may make a day for the table-end and rescue readings. Over it they
     * are skipped and the import carries on without them. 0 turns every such call off.
     */
    'daily_calls_per_business' => (int) env('ANTHROPIC_DAILY_CALLS_PER_BUSINESS', 100),

    'grid' => [
        'max_rows' => (int) env('ANTHROPIC_GRID_MAX_ROWS', 60),
        'max_columns' => (int) env('ANTHROPIC_GRID_MAX_COLUMNS', 60),
        'max_cell_characters' => (int) env('ANTHROPIC_GRID_MAX_CELL_CHARACTERS', 60),
        'max_characters' => (int) env('ANTHROPIC_GRID_MAX_CHARACTERS', 20000),
    ],

];
