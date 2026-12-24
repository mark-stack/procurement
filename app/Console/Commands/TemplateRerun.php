<?php

namespace App\Console\Commands;

use App\Models\Template;
use App\Services\TemplateReverification;
use Illuminate\Console\Command;

class TemplateRerun extends Command
{
    protected $signature = 'template:rerun {template : The template id}';

    protected $description = 'Re-read a template\'s sample with the current code, judge what changed, and record a round';

    public function handle(TemplateReverification $reverification): int
    {
        $template = Template::with('business')->find($this->argument('template'));

        if ($template === null) {
            $this->error('No such template.');

            return self::FAILURE;
        }

        $round = $reverification->run($template);

        $this->info(sprintf('Round %d: %d units, %d correct, %d incorrect, %d unjudged (%d judged again).', $round->number, $round->units, $round->correct, $round->incorrect, $round->unjudged, $round->rejudged));
        $this->line($round->passed() ? 'Clean: the template is verified and can be released.' : ($round->error ?? 'Not clean yet.'));

        return $round->passed() ? self::SUCCESS : self::FAILURE;
    }
}
