<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        /*
         * Never the real disk. Uploads are kept on 'local' under a folder named for the row's id, and
         * every test database restarts its ids at 1 - so a test that finishes "upload 1" used to delete
         * the real folder of the developer's own queued upload 1, and the worker then failed it for a
         * file that was no longer there.
         */
        Storage::fake('local');
    }
}
