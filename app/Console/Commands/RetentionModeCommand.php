<?php

namespace App\Console\Commands;

use App\Retention\RetentionMode;
use Illuminate\Console\Command;
use InvalidArgumentException;

/** Включить или выключить сроки хранения. */
class RetentionModeCommand extends Command
{
    protected $signature = 'retention:mode {mode? : off, report или ask; без аргумента — показать текущий}';

    protected $description = 'Режим сроков хранения: off, report (отчёт), ask (вопросы агентам)';

    public function handle(): int
    {
        $mode = $this->argument('mode');
        if (is_string($mode)) {
            try {
                RetentionMode::set($mode);
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }
        $this->info('Режим: '.RetentionMode::current().', вопросы с: '.(RetentionMode::askedSince()?->format('d.m.Y H:i') ?? '—'));

        return self::SUCCESS;
    }
}
