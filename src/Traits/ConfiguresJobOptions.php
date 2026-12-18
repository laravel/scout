<?php

namespace Laravel\Scout\Traits;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Database\Eloquent\Model;

trait ConfiguresJobOptions
{
    /**
     * The number of times the job may be attempted.
     *
     * @var int|null
     */
    public $tries;

    /**
     * The number of seconds to wait before retrying the job when encountering an uncaught exception.
     *
     * @var int|null
     */
    public $backoff;

    /**
     * The maximum number of unhandled exceptions to allow before failing.
     *
     * @var int|null
     */
    public $maxExceptions;

    /**
     * Indicates if the job should be marked as failed on timeout.
     *
     * @var bool
     */
    public $failOnTimeout = true;

    /**
     * The number of seconds to debounce the job for.
     *
     * @var int|null
     */
    public $debounceFor;

    /**
     * The maximum number of seconds the job can be debounced before it is forced to run.
     *
     * @var int|null
     */
    public $debounceMaxWait;

    /**
     * Configure the job.
     *
     * @return void
     */
    protected function configureJob(): void
    {
        if (! isset($this->tries) && ! is_null($tries = config('scout.jobs.tries'))) {
            $this->tries = $tries;
        }

        if (! isset($this->backoff) &&
            ! method_exists($this, 'backoff') &&
            ! is_null($backoff = config('scout.jobs.backoff'))) {
            $this->backoff = $backoff;
        }

        if (! isset($this->maxExceptions) &&
            ! is_null($maxExceptions = config('scout.jobs.max_exceptions'))) {
            $this->maxExceptions = $maxExceptions;
        }

        if (! isset($this->debounceFor) &&
            ! $this instanceof ShouldBeUnique &&
            ! is_null($debounceFor = config('scout.jobs.debounce_for'))) {
            $this->debounceFor = $debounceFor;
        }

        if (! isset($this->debounceMaxWait) &&
            ! $this instanceof ShouldBeUnique &&
            ! is_null($debounceMaxWait = config('scout.jobs.debounce_max_wait'))) {
            $this->debounceMaxWait = $debounceMaxWait;
        }
    }

    /**
     * Get the debounce identifier for the job.
     *
     * @return string
     */
    public function debounceId()
    {
        return md5(json_encode([
            $this->models->getQueueableClass(),
            $this->models->map(function (Model $model) {
                return $model->getScoutKey();
            })->sort()->values()->all(),
        ]));
    }
}
