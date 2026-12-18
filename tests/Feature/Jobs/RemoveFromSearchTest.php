<?php

namespace Laravel\Scout\Tests\Feature\Jobs;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Queue\Attributes\DebounceFor;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Scout\Jobs\RemoveableScoutCollection;
use Laravel\Scout\Jobs\RemoveFromSearch;
use Laravel\Scout\Jobs\RemoveFromSearchUniquely;
use Laravel\Scout\Tests\Fixtures\OverriddenRemoveFromSearch;
use Mockery as m;
use Orchestra\Testbench\Attributes\WithConfig;
use Orchestra\Testbench\Attributes\WithMigration;
use Orchestra\Testbench\Concerns\WithWorkbench;
use Orchestra\Testbench\TestCase;
use Workbench\App\Models\Chirp;
use Workbench\App\Models\SearchableUser;
use Workbench\Database\Factories\ChirpFactory;
use Workbench\Database\Factories\SearchableUserFactory;

#[WithConfig('scout.driver', 'testing')]
#[WithConfig('scout.after_commit', false)]
#[WithConfig('scout.soft_delete', false)]
#[WithMigration]
class RemoveFromSearchTest extends TestCase
{
    use LazilyRefreshDatabase;
    use WithWorkbench;

    public function test_handle_passes_the_collection_to_engine()
    {
        $model = SearchableUserFactory::new()->create();

        $job = new RemoveFromSearch($models = RemoveableScoutCollection::make([$model]));

        $this->app->make('scout.spied')->shouldReceive('delete')->with(m::type(RemoveableScoutCollection::class))->once();

        $job->handle();
    }

    public function test_models_are_deserialized_without_the_database()
    {
        $model = SearchableUserFactory::new()->create(['id' => 1234]);

        $job = new RemoveFromSearch($models = RemoveableScoutCollection::make([$model]));

        $job = unserialize(serialize($job));

        $this->assertInstanceOf(RemoveableScoutCollection::class, $job->models);
        $this->assertCount(1, $job->models);
        $this->assertInstanceOf(SearchableUser::class, $job->models->first());
        $this->assertSame(1234, $job->models->first()->getScoutKey());
    }

    public function test_models_are_deserialized_without_the_database_using_custom_scout_key()
    {
        $model = ChirpFactory::new()->create(['scout_id' => $uuid = Str::uuid()]);

        $job = new RemoveFromSearch($models = RemoveableScoutCollection::make([$model]));

        $job = unserialize(serialize($job));

        $this->assertInstanceOf(RemoveableScoutCollection::class, $job->models);
        $this->assertCount(1, $job->models);
        $this->assertInstanceOf(Chirp::class, $job->models->first());
        $this->assertEquals($uuid, $job->models->first()->getScoutKey());
        $this->assertEquals('scout_id', $job->models->first()->getScoutKeyName());
    }

    #[WithConfig('scout.jobs.tries', 3)]
    #[WithConfig('scout.jobs.backoff', [1, 5, 10])]
    #[WithConfig('scout.jobs.max_exceptions', 2)]
    #[WithConfig('scout.jobs.debounce_for', 10)]
    #[WithConfig('scout.jobs.debounce_max_wait', 60)]
    public function test_job_properties_are_set_from_config()
    {
        $model = SearchableUserFactory::new()->create();

        $job = new RemoveFromSearch(Collection::make([$model]));

        $this->assertSame(3, $job->tries);
        $this->assertSame([1, 5, 10], $job->backoff);
        $this->assertSame(2, $job->maxExceptions);
        $this->assertSame(10, $job->debounceFor);
        $this->assertSame(60, $job->debounceMaxWait);
    }

    public function test_job_properties_are_not_set_without_config()
    {
        $model = SearchableUserFactory::new()->create();

        $job = new RemoveFromSearch(Collection::make([$model]));

        $this->assertNull($job->tries);
        $this->assertNull($job->backoff);
        $this->assertNull($job->maxExceptions);
        $this->assertNull($job->debounceFor);
        $this->assertNull($job->debounceMaxWait);
    }

    #[WithConfig('scout.jobs.tries', 1)]
    #[WithConfig('scout.jobs.backoff', [1, 5, 10])]
    #[WithConfig('scout.jobs.max_exceptions', 1)]
    public function test_subclass_job_properties_are_not_overridden_by_config()
    {
        $model = SearchableUserFactory::new()->create();

        $job = new OverriddenRemoveFromSearch(Collection::make([$model]));

        $this->assertSame(5, $job->tries);
        $this->assertSame([2, 4, 8, 16, 32], $job->backoff());
        $this->assertSame(3, $job->maxExceptions);
    }

    #[WithConfig('scout.jobs.debounce_for', 10)]
    #[WithConfig('scout.jobs.debounce_max_wait', 60)]
    public function test_subclass_debounce_properties_are_not_overridden_by_config()
    {
        $model = SearchableUserFactory::new()->create();

        $job = new class(Collection::make([$model])) extends RemoveFromSearch
        {
            public $debounceFor = 20;

            public $debounceMaxWait = 120;
        };

        $this->assertSame(20, $job->debounceFor);
        $this->assertSame(120, $job->debounceMaxWait);
    }

    #[WithConfig('scout.jobs.debounce_for', 10)]
    #[WithConfig('scout.jobs.debounce_max_wait', 60)]
    public function test_debounce_properties_are_not_set_on_unique_jobs()
    {
        $model = SearchableUserFactory::new()->create();

        $job = new RemoveFromSearchUniquely(Collection::make([$model]));

        $this->assertNull($job->debounceFor);
        $this->assertNull($job->debounceMaxWait);
    }

    public function test_job_fails_on_timeout_by_default()
    {
        $model = SearchableUserFactory::new()->create();

        $job = new RemoveFromSearch(Collection::make([$model]));

        $this->assertTrue($job->failOnTimeout);
    }

    public function test_subclass_can_opt_out_of_failing_on_timeout()
    {
        $model = SearchableUserFactory::new()->create();

        $job = new OverriddenRemoveFromSearch(Collection::make([$model]));

        $this->assertFalse($job->failOnTimeout);
    }

    public function test_unique_id_is_based_on_the_class_and_scout_keys()
    {
        $models = SearchableUserFactory::new()->count(2)->create();

        $expected = md5(json_encode([
            SearchableUser::class,
            $models->map->getScoutKey()->sort()->values()->all(),
        ]));

        $this->assertSame($expected, (new RemoveFromSearchUniquely($models))->uniqueId());
    }

    public function test_unique_id_is_not_affected_by_model_order()
    {
        $models = SearchableUserFactory::new()->count(3)->create();

        $this->assertSame(
            (new RemoveFromSearchUniquely($models))->uniqueId(),
            (new RemoveFromSearchUniquely($models->reverse()->values()))->uniqueId()
        );
    }

    public function test_unique_id_differs_for_different_models()
    {
        $first = SearchableUserFactory::new()->count(2)->create();
        $second = SearchableUserFactory::new()->count(2)->create();

        $this->assertNotSame(
            (new RemoveFromSearchUniquely($first))->uniqueId(),
            (new RemoveFromSearchUniquely($second))->uniqueId()
        );
    }

    #[WithConfig('scout.queue', true)]
    #[WithConfig('scout.jobs.debounce_for', 10)]
    public function test_queued_job_is_delayed_by_the_debounce_time()
    {
        if (! class_exists(DebounceFor::class)) {
            $this->markTestSkipped('Debouncing jobs requires Laravel 13.6 or later.');
        }

        Queue::fake();

        $model = SearchableUserFactory::new()->create();

        $model->queueRemoveFromSearch(Collection::make([$model]));

        Queue::assertPushed(RemoveFromSearch::class, function ($job) {
            return $job->delay === 10;
        });
    }

    public function test_debounce_id_is_based_on_the_class_and_scout_keys()
    {
        $models = SearchableUserFactory::new()->count(2)->create();

        $expected = md5(json_encode([
            SearchableUser::class,
            $models->map->getScoutKey()->sort()->values()->all(),
        ]));

        $this->assertSame($expected, (new RemoveFromSearch($models))->debounceId());
    }

    public function test_debounce_id_uses_a_custom_scout_key()
    {
        $models = ChirpFactory::new()->count(2)->create();

        $expected = md5(json_encode([
            Chirp::class,
            $models->pluck('scout_id')->sort()->values()->all(),
        ]));

        $this->assertSame($expected, (new RemoveFromSearch($models))->debounceId());
    }

    public function test_debounce_id_is_not_affected_by_model_order()
    {
        $models = SearchableUserFactory::new()->count(3)->create();

        $this->assertSame(
            (new RemoveFromSearch($models))->debounceId(),
            (new RemoveFromSearch($models->reverse()->values()))->debounceId()
        );
    }

    public function test_debounce_id_differs_for_different_models()
    {
        $first = SearchableUserFactory::new()->count(2)->create();
        $second = SearchableUserFactory::new()->count(2)->create();

        $this->assertNotSame(
            (new RemoveFromSearch($first))->debounceId(),
            (new RemoveFromSearch($second))->debounceId()
        );
    }
}
