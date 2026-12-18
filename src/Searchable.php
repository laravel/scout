<?php

namespace Laravel\Scout;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Str;
use Laravel\Scout\Attributes\SearchableAs;
use Laravel\Scout\Attributes\SearchUsing;
use ReflectionClass;

trait Searchable
{
    /**
     * The resolved class attributes for each searchable model.
     *
     * @var array<string, object|null>
     */
    protected static $resolvedSearchAttributes = [];

    /**
     * Additional metadata attributes managed by Scout.
     *
     * @var array
     */
    protected $scoutMetadata = [];

    /**
     * Boot the trait.
     *
     * @return void
     */
    public static function bootSearchable()
    {
        static::addGlobalScope(new SearchableScope);

        $whenBootedCallback = function () {
            static::observe(new ModelObserver);

            (new static)->registerSearchableMacros();
        };

        if (method_exists(static::class, 'whenBooted')) {
            static::whenBooted($whenBootedCallback);
        } else {
            $whenBootedCallback();
        }
    }

    /**
     * Register the searchable macros.
     *
     * @return void
     */
    public function registerSearchableMacros()
    {
        $self = $this;

        BaseCollection::macro('searchable', function () use ($self) {
            $self->queueMakeSearchable($this);
        });

        BaseCollection::macro('unsearchable', function () use ($self) {
            $self->queueRemoveFromSearch($this);
        });

        BaseCollection::macro('searchableSync', function () use ($self) {
            $self->syncMakeSearchable($this);
        });

        BaseCollection::macro('unsearchableSync', function () use ($self) {
            $self->syncRemoveFromSearch($this);
        });
    }

    /**
     * Dispatch the job to make the given models searchable.
     *
     * @param  \Illuminate\Database\Eloquent\Collection  $models
     * @return void
     */
    public function queueMakeSearchable($models)
    {
        if ($models->isEmpty()) {
            return;
        }

        if (! config('scout.queue')) {
            return $this->syncMakeSearchable($models);
        }

        dispatch((new Scout::$makeSearchableJob($models))
                ->onQueue($models->first()->syncWithSearchUsingQueue())
                ->onConnection($models->first()->syncWithSearchUsing()));
    }

    /**
     * Synchronously make the given models searchable.
     *
     * @param  \Illuminate\Database\Eloquent\Collection  $models
     * @return void
     */
    public function syncMakeSearchable($models)
    {
        if ($models->isEmpty()) {
            return;
        }

        return $models->first()->makeSearchableUsing($models)->first()->searchableUsing()->update($models);
    }

    /**
     * Dispatch the job to make the given models unsearchable.
     *
     * @param  \Illuminate\Database\Eloquent\Collection  $models
     * @return void
     */
    public function queueRemoveFromSearch($models)
    {
        if ($models->isEmpty()) {
            return;
        }

        if (! config('scout.queue')) {
            return $this->syncRemoveFromSearch($models);
        }

        dispatch(new Scout::$removeFromSearchJob($models))
            ->onQueue($models->first()->syncWithSearchUsingQueue())
            ->onConnection($models->first()->syncWithSearchUsing());
    }

    /**
     * Synchronously make the given models unsearchable.
     *
     * @param  \Illuminate\Database\Eloquent\Collection  $models
     * @return void
     */
    public function syncRemoveFromSearch($models)
    {
        if ($models->isEmpty()) {
            return;
        }

        return $models->first()->searchableUsing()->delete($models);
    }

    /**
     * Determine if the model should be searchable.
     *
     * @return bool
     */
    public function shouldBeSearchable()
    {
        return true;
    }

    /**
     * When updating a model, this method determines if we should update the search index.
     *
     * @return bool
     */
    public function searchIndexShouldBeUpdated()
    {
        return true;
    }

    /**
     * Perform a search against the model's indexed data.
     *
     * @param  string  $query
     * @param  \Closure  $callback
     * @return \Laravel\Scout\Builder<static>
     */
    public static function search($query = '', $callback = null)
    {
        return app(static::$scoutBuilder ?? Builder::class, [
            'model' => new static,
            'query' => $query,
            'callback' => $callback,
            'softDelete' => static::usesSoftDelete() && config('scout.soft_delete', false),
        ]);
    }

    /**
     * Make all instances of the model searchable.
     *
     * @param  int  $chunk
     * @return void
     */
    public static function makeAllSearchable($chunk = null)
    {
        static::makeAllSearchableQuery()->searchable($chunk);
    }

    /**
     * Get a query builder for making all instances of the model searchable.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public static function makeAllSearchableQuery()
    {
        $self = new static;

        $softDelete = static::usesSoftDelete() && config('scout.soft_delete', false);

        return $self->newQuery()
            ->when(true, function ($query) use ($self) {
                $self->makeAllSearchableUsing($query);
            })
            ->when($softDelete, function ($query) {
                $query->withTrashed();
            })
            ->orderBy(
                $self->qualifyColumn($self->getScoutKeyName())
            );
    }

    /**
     * Modify the collection of models being made searchable.
     *
     * @param  \Illuminate\Support\Collection  $models
     * @return \Illuminate\Support\Collection
     */
    public function makeSearchableUsing(BaseCollection $models)
    {
        $relations = $this->searchableRelations();

        if ($relations !== [] && $models instanceof EloquentCollection) {
            $models->loadMissing($relations);
        }

        return $models;
    }

    /**
     * Modify the query used to retrieve models when making all of the models searchable.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    protected function makeAllSearchableUsing(EloquentBuilder $query)
    {
        return $query;
    }

    /**
     * Make the given model instance searchable.
     *
     * @return void
     */
    public function searchable()
    {
        $this->newCollection([$this])->searchable();
    }

    /**
     * Synchronously make the given model instance searchable.
     *
     * @return void
     */
    public function searchableSync()
    {
        $this->newCollection([$this])->searchableSync();
    }

    /**
     * Remove all instances of the model from the search index.
     *
     * @return void
     */
    public static function removeAllFromSearch()
    {
        $self = new static;

        $self->searchableUsing()->flush($self);
    }

    /**
     * Remove the given model instance from the search index.
     *
     * @return void
     */
    public function unsearchable()
    {
        $this->newCollection([$this])->unsearchable();
    }

    /**
     * Synchronously remove the given model instance from the search index.
     *
     * @return void
     */
    public function unsearchableSync()
    {
        $this->newCollection([$this])->unsearchableSync();
    }

    /**
     * Determine if the model existed in the search index prior to an update.
     *
     * @return bool
     */
    public function wasSearchableBeforeUpdate()
    {
        return true;
    }

    /**
     * Determine if the model existed in the search index prior to deletion.
     *
     * @return bool
     */
    public function wasSearchableBeforeDelete()
    {
        return true;
    }

    /**
     * Get the requested models from an array of object IDs.
     *
     * @param  \Laravel\Scout\Builder  $builder
     * @param  array  $ids
     * @return mixed
     */
    public function getScoutModelsByIds(Builder $builder, array $ids)
    {
        return $this->queryScoutModelsByIds($builder, $ids)->get();
    }

    /**
     * Get a query builder for retrieving the requested models from an array of object IDs.
     *
     * @param  \Laravel\Scout\Builder  $builder
     * @param  array  $ids
     * @return mixed
     */
    public function queryScoutModelsByIds(Builder $builder, array $ids)
    {
        $query = static::usesSoftDelete()
            ? $this->withTrashed()
            : $this->newQuery();

        if ($builder->queryCallback) {
            call_user_func($builder->queryCallback, $query);
        }

        $whereIn = in_array($this->getScoutKeyType(), ['int', 'integer']) ?
            'whereIntegerInRaw' :
            'whereIn';

        return $query->{$whereIn}(
            $this->qualifyColumn($this->getScoutKeyName()), $ids
        );
    }

    /**
     * Enable search syncing for this model.
     *
     * @return void
     */
    public static function enableSearchSyncing()
    {
        ModelObserver::enableSyncingFor(get_called_class());
    }

    /**
     * Disable search syncing for this model.
     *
     * @return void
     */
    public static function disableSearchSyncing()
    {
        ModelObserver::disableSyncingFor(get_called_class());
    }

    /**
     * Temporarily disable search syncing for the given callback.
     *
     * @param  callable  $callback
     * @return mixed
     */
    public static function withoutSyncingToSearch($callback)
    {
        static::disableSearchSyncing();

        try {
            return $callback();
        } finally {
            static::enableSearchSyncing();
        }
    }

    /**
     * Get the index name for the model when searching.
     *
     * @return string
     */
    public function searchableAs()
    {
        return config('scout.prefix').($this->resolveSearchableAsFromAttribute() ?? $this->getTable());
    }

    /**
     * Resolve the index name from the SearchableAs attribute.
     *
     * @return string|null
     */
    public function resolveSearchableAsFromAttribute()
    {
        $reflection = new ReflectionClass(static::class);

        do {
            $attributes = $reflection->getAttributes(SearchableAs::class);

            if ($attributes !== []) {
                return $attributes[0]->newInstance()->index;
            }
        } while ($reflection = $reflection->getParentClass());

        return null;
    }

    /**
     * Get the index name for the model when indexing.
     *
     * @return string
     */
    public function indexableAs()
    {
        return $this->searchableAs();
    }

    /**
     * Get the database column that stores the searchable embedding.
     *
     * @return string
     */
    public function searchableEmbeddingColumn()
    {
        return 'embedding';
    }

    /**
     * Get the indexable data array for the model.
     *
     * @return array
     */
    public function toSearchableArray()
    {
        $fields = $this->searchableFields();

        if ($fields === null) {
            return $this->toArray();
        }

        $aliases = array_flip($this->searchableFieldAliases());

        $searchable = [];

        foreach ($fields as $field) {
            $segments = $this->searchableFieldSegments($field);

            $value = $this->resolveSearchableFieldValue($this, $segments);

            if (isset($aliases[$field])) {
                $searchable[$aliases[$field]] = $value;
            } else {
                data_set($searchable, implode('.', $segments), $value);
            }
        }

        return $searchable;
    }

    /**
     * Get the fields named by the SearchUsing attribute, if the model has one.
     *
     * @return array<int, string>|null
     */
    public function searchableFields()
    {
        $fields = static::resolveSearchAttribute(SearchUsing::class)?->fields;

        return $fields === null ? null : array_values($fields);
    }

    /**
     * Get the fields given an alias by the SearchUsing attribute, keyed by their alias.
     *
     * @return array<string, string>
     */
    public function searchableFieldAliases()
    {
        return array_filter(
            static::resolveSearchAttribute(SearchUsing::class)?->fields ?? [],
            fn ($key) => is_string($key),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Resolve the given attribute from the model class or its nearest parent that declares it.
     *
     * @template TAttribute of object
     *
     * @param  class-string<TAttribute>  $attributeClass
     * @return TAttribute|null
     */
    public static function resolveSearchAttribute(string $attributeClass)
    {
        $key = static::class.'@'.$attributeClass;

        if (array_key_exists($key, static::$resolvedSearchAttributes)) {
            return static::$resolvedSearchAttributes[$key];
        }

        $reflection = new ReflectionClass(static::class);

        do {
            if ($attributes = $reflection->getAttributes($attributeClass)) {
                return static::$resolvedSearchAttributes[$key] = $attributes[0]->newInstance();
            }
        } while ($reflection = $reflection->getParentClass());

        return static::$resolvedSearchAttributes[$key] = null;
    }

    /**
     * Get the relationships the searchable fields read from, such as "author" for "author.name".
     *
     * @return array<int, string>
     */
    public function searchableRelations()
    {
        return collect($this->searchableFields() ?? [])
            ->map(fn ($field) => Str::before($field, '->'))
            ->filter(fn ($path) => str_contains($path, '.') && $this->isRelation(Str::before($path, '.')))
            ->map(fn ($path) => Str::beforeLast($path, '.'))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Split a searchable field, such as "author.meta->title", into its relationships, attribute, and JSON keys.
     *
     * @param  string  $field
     * @return array<int, string>
     */
    protected function searchableFieldSegments(string $field)
    {
        return array_merge(
            explode('.', Str::before($field, '->')),
            str_contains($field, '->') ? explode('->', Str::after($field, '->')) : [],
        );
    }

    /**
     * Resolve the value of a searchable field, collecting it from each model of a "many" relationship.
     *
     * @param  mixed  $target
     * @param  array<int, string>  $segments
     * @return mixed
     */
    protected function resolveSearchableFieldValue($target, array $segments)
    {
        foreach ($segments as $index => $segment) {
            if ($target instanceof BaseCollection) {
                return $target->map(fn ($item) => $this->resolveSearchableFieldValue($item, array_slice($segments, $index)))
                    ->flatten()
                    ->all();
            }

            if (is_string($target) && is_array($decoded = json_decode($target, true))) {
                $target = $decoded;
            }

            $target = data_get($target, $segment);
        }

        return $target;
    }

    /**
     * Get the Scout engine for the model.
     *
     * @return mixed
     */
    public function searchableUsing()
    {
        return app(EngineManager::class)->engine();
    }

    /**
     * Get the queue connection that should be used when syncing.
     *
     * @return string
     */
    public function syncWithSearchUsing()
    {
        return config('scout.queue.connection') ?: config('queue.default');
    }

    /**
     * Get the queue that should be used with syncing.
     *
     * @return string
     */
    public function syncWithSearchUsingQueue()
    {
        return config('scout.queue.queue');
    }

    /**
     * Sync the soft deleted status for this model into the metadata.
     *
     * @return $this
     */
    public function pushSoftDeleteMetadata()
    {
        return $this->withScoutMetadata('__soft_deleted', $this->trashed() ? 1 : 0);
    }

    /**
     * Get all Scout related metadata.
     *
     * @return array
     */
    public function scoutMetadata()
    {
        return $this->scoutMetadata;
    }

    /**
     * Set a Scout related metadata.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return $this
     */
    public function withScoutMetadata($key, $value)
    {
        $this->scoutMetadata[$key] = $value;

        return $this;
    }

    /**
     * Get the value used to index the model.
     *
     * @return mixed
     */
    public function getScoutKey()
    {
        return $this->getKey();
    }

    /**
     * Get the auto-incrementing key type for querying models.
     *
     * @return string
     */
    public function getScoutKeyType()
    {
        return $this->getKeyType();
    }

    /**
     * Get the key name used to index the model.
     *
     * @return mixed
     */
    public function getScoutKeyName()
    {
        return $this->getKeyName();
    }

    /**
     * Determine if the current class should use soft deletes with searching.
     *
     * @return bool
     */
    protected static function usesSoftDelete()
    {
        return in_array(SoftDeletes::class, class_uses_recursive(get_called_class()));
    }
}
