<?php

namespace App\Console\Commands;

use App\Http\Controllers\AdminTemplateImportedRowsController;
use App\Models\Template;
use App\Services\TemplateFixBrief as Brief;
use Illuminate\Console\Command;

class TemplateFixBrief extends Command
{
    protected $signature = 'template:fix-brief {template : The template id}';

    protected $description = 'Print the failing review verdicts of a template as a brief for Claude Code';

    public function handle(Brief $brief): int
    {
        $template = Template::with('business')->find($this->argument('template'));

        if ($template === null) {
            $this->error('No such template.');

            return self::FAILURE;
        }

        $this->line($brief->build($template, app(AdminTemplateImportedRowsController::class)->payload($template->business, $template)));

        return self::SUCCESS;
    }
}
