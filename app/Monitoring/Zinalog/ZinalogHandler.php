<?php

namespace App\Monitoring\Zinalog;

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\LogRecord;
use Throwable;

/**
 * Added to the default log channel by SettingsServiceProvider. The channel's
 * own handlers still write every record locally, whatever happens here.
 */
final class ZinalogHandler extends AbstractProcessingHandler
{
    public function __construct(private readonly Zinalog $zinalog)
    {
        parent::__construct();
    }

    protected function write(LogRecord $record): void
    {
        try {
            $this->zinalog->capture($record);
        } catch (Throwable) {
            // Reporting an error must never cause one.
        }
    }
}
