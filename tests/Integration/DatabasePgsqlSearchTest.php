<?php

namespace Laravel\Scout\Tests\Integration;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Laravel\Scout\Attributes\SearchUsing;
use Laravel\Scout\Attributes\SearchUsingFullText;
use Laravel\Scout\Searchable;
use Orchestra\Testbench\Attributes\RequiresEnv;
use Orchestra\Testbench\Concerns\WithWorkbench;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

/**
 * @group pgsql
 */
#[Group('pgsql')]
#[RequiresEnv('PGSQL_TEST_DATABASE')]
class DatabasePgsqlSearchTest extends TestCase
{
    use WithWorkbench;

    protected function defineEnvironment($app)
    {
        $app['config']->set('scout.driver', 'database');
        $app['config']->set('database.default', 'pgsql_testing');
        $app['config']->set('database.connections.pgsql_testing', [
            'driver' => 'pgsql',
            'host' => env('PGSQL_TEST_HOST', '127.0.0.1'),
            'port' => env('PGSQL_TEST_PORT', 5432),
            'database' => env('PGSQL_TEST_DATABASE'),
            'username' => env('PGSQL_TEST_USERNAME', 'postgres'),
            'password' => env('PGSQL_TEST_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'schema' => 'public',
            'sslmode' => 'prefer',
        ]);
        $app['config']->set('database.connections.pgsql_prefixed', array_merge(
            $app['config']->get('database.connections.pgsql_testing'), ['prefix' => 'pre_', 'prefix_indexes' => true]
        ));
    }

    protected function setUp(): void
    {
        parent::setUp();

        DB::statement('create extension if not exists pg_trgm');

        Schema::dropIfExists('scout_posts');
        Schema::create('scout_posts', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('body')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->searchable(['title' => 'A', 'body' => 'D'], 'english', ['title']);
        });
    }

    protected function tearDown(): void
    {
        if ($this->app) {
            config(['database.default' => 'pgsql_testing']);

            Schema::dropIfExists('scout_comments');
            Schema::dropIfExists('scout_posts');
            Schema::connection('pgsql_prefixed')->dropIfExists('scout_posts');
            DB::statement('drop schema if exists scout_tenant cascade');
        }

        parent::tearDown();
    }

    public function test_searchable_creates_generated_vector_and_gin_indexes()
    {
        $this->assertSame(
            ['scout_posts_search_vector_index' => 'CREATE INDEX scout_posts_search_vector_index ON public.scout_posts USING gin (search_vector)',
                'scout_posts_title_trigram' => 'CREATE INDEX scout_posts_title_trigram ON public.scout_posts USING gin (title gin_trgm_ops)'],
            $this->indexes()
        );

        Schema::table('scout_posts', fn (Blueprint $table) => $table->dropSearchable(['title']));

        $this->assertSame([], $this->indexes());
        $this->assertFalse(Schema::hasColumn('scout_posts', 'search_vector'));
    }

    public function test_searchable_can_be_added_to_an_existing_table()
    {
        Schema::table('scout_posts', fn (Blueprint $table) => $table->dropSearchable(['title']));
        PgsqlPost::create(['title' => 'Laravel Scout']);

        Schema::table('scout_posts', fn (Blueprint $table) => $table->searchable(['title', 'body']));

        $this->assertSame(['scout_posts_search_vector_index'], array_keys($this->indexes()));
        $this->assertSame(['Laravel Scout'], PgsqlPost::search('scout')->get()->pluck('title')->all());
    }

    public function test_searchable_creates_the_trigram_extension()
    {
        DB::statement('drop extension pg_trgm cascade');
        Schema::table('scout_posts', fn (Blueprint $table) => $table->dropSearchable());

        try {
            Schema::table('scout_posts', fn (Blueprint $table) => $table->searchable(['title'], 'english', ['title']));

            $this->assertTrue(DB::selectOne("select exists(select 1 from pg_extension where extname = 'pg_trgm') as installed")->installed);
        } finally {
            DB::statement('create extension if not exists pg_trgm');
        }
    }

    public function test_weighted_vector_search_ranks_title_matches_first_and_matches_null_columns()
    {
        PgsqlPost::create(['title' => 'Queues', 'body' => 'Scout keeps search indexes in sync']);
        PgsqlPost::create(['title' => 'Laravel Scout', 'body' => null]);
        PgsqlPost::create(['title' => 'Horizon', 'body' => 'Queue dashboard']);

        $this->assertSame(['Laravel Scout', 'Queues'], PgsqlPost::search('scout')->get()->pluck('title')->all());
    }

    public function test_query_modes()
    {
        PgsqlPost::create(['title' => 'Shah Rukh Khan', 'body' => 'Romance']);
        PgsqlPost::create(['title' => 'Salman Khan', 'body' => 'Action']);

        $this->assertSame(['Shah Rukh Khan'], PgsqlWebsearchPost::search('khan -salman')->get()->pluck('title')->all());
        $this->assertSame(['Shah Rukh Khan'], PgsqlPhrasePost::search('rukh khan')->get()->pluck('title')->all());
        $this->assertSame([], PgsqlPhrasePost::search('khan rukh')->get()->all());
    }

    public function test_per_query_options_override_the_model_options()
    {
        PgsqlPost::create(['title' => 'Shah Rukh Khan', 'body' => 'Romance']);
        PgsqlPost::create(['title' => 'Salman Khan', 'body' => 'Action']);

        $this->assertSame(['Shah Rukh Khan'], PgsqlPost::search('khan -salman')->options(['mode' => 'websearch'])->get()->pluck('title')->all());
        $this->assertSame(['Salman Khan'], PgsqlPhrasePost::search('salman')->options(['mode' => 'plain'])->get()->pluck('title')->all());
        $this->assertSame(['Salman Khan'], PgsqlPost::search('salman khn')->options(['mode' => 'websearch'])->get()->pluck('title')->all());
        $this->assertCount(2, PgsqlPost::search('khan')->options(['vector' => [0.1, 0.2], 'hybrid' => ['semanticRatio' => 0.5]])->get());
        $this->assertCount(2, PgsqlExpressionPost::search('khan')->options(['vector' => [0.1, 0.2]])->get());
    }

    public function test_invalid_per_query_options_throw()
    {
        $this->expectException(InvalidArgumentException::class);

        PgsqlPost::search('khan')->options(['rank' => 'pg_sleep(1) + ts_rank'])->get();
    }

    public function test_expression_search_uses_a_custom_text_search_config()
    {
        DB::statement('drop text search configuration if exists public.scout_simple');
        DB::statement('create text search configuration public.scout_simple (copy = simple)');

        PgsqlExpressionPost::create(['title' => 'The Godfather', 'body' => 'Crime']);

        $this->assertSame([], PgsqlExpressionPost::search('the')->get()->all());
        $this->assertSame(['The Godfather'], PgsqlExpressionPost::search('the')->options(['language' => 'public.scout_simple'])->get()->pluck('title')->all());
    }

    public function test_missing_trigram_extension_throws()
    {
        DB::statement('create schema scout_tenant');
        config(['database.connections.pgsql_tenant' => array_merge(config('database.connections.pgsql_testing'), ['search_path' => 'scout_tenant'])]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('requires the pg_trgm extension');

        PgsqlSearchPathPost::search('godfather')->get();
    }

    public function test_blend_mode_and_ts_rank_cd()
    {
        PgsqlPost::create(['title' => 'The Godfather']);
        PgsqlPost::create(['title' => 'Godfather cameo']);
        PgsqlPost::create(['title' => 'Godzilla']);

        // Equal full-text ranks fall back to the newest row, unless trigram similarity breaks the tie...
        $this->assertSame(['Godfather cameo', 'The Godfather'], PgsqlPost::search('godfather')->get()->pluck('title')->all());
        $this->assertSame(['The Godfather', 'Godfather cameo'], PgsqlPost::search('godfather')->options(['trigram_mode' => 'blend'])->get()->pluck('title')->all());
        $this->assertCount(2, PgsqlPost::search('godfather')->options(['rank' => 'ts_rank_cd'])->get());
        $this->assertSame(['The Godfather', 'Godfather cameo'], PgsqlPost::search('godfathr')->options(['trigram_mode' => 'blend'])->get()->pluck('title')->all());
    }

    public function test_simple_pagination_keeps_falling_back_on_later_pages()
    {
        PgsqlPost::create(['title' => 'The Godfather']);
        PgsqlPost::create(['title' => 'The Godfather Part II']);

        $this->assertSame(['The Godfather Part II'], PgsqlPost::search('godfathr')->simplePaginate(1, 'page', 2)->pluck('title')->all());
    }

    public function test_equally_ranked_results_paginate_without_duplicates()
    {
        foreach (range(1, 5) as $i) {
            PgsqlPost::create(['title' => 'Same title']);
        }

        $ids = collect(range(1, 5))->flatMap(
            fn ($page) => PgsqlPost::search('same')->paginate(1, 'page', $page)->pluck('id')
        );

        $this->assertSame([5, 4, 3, 2, 1], $ids->all());
    }

    public function test_trigram_fallback_runs_only_when_full_text_finds_nothing()
    {
        PgsqlPost::create(['title' => 'The Godfather']);
        PgsqlPost::create(['title' => 'Godzilla']);

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->assertSame(['The Godfather'], PgsqlPost::search('godfather')->get()->pluck('title')->all());
        $this->assertCount(0, array_filter($queries, fn ($sql) => str_contains($sql, '% ?')));

        $this->assertSame(['The Godfather'], PgsqlPost::search('godfathr')->get()->pluck('title')->all());

        $page = PgsqlPost::search('godfathr')->paginate(10);
        $this->assertSame(1, $page->total());
        $this->assertSame(['The Godfather'], $page->pluck('title')->all());

        $this->assertSame(['The Godfather'], PgsqlPost::search('godfathr')->simplePaginate(10)->pluck('title')->all());
        $this->assertSame([], PgsqlPost::search('nothing like it')->get()->all());
    }

    public function test_search_without_a_vector_column_uses_expression_ranking()
    {
        PgsqlExpressionPost::create(['title' => 'Queues', 'body' => 'Scout keeps search indexes in sync']);
        PgsqlExpressionPost::create(['title' => 'Laravel Scout', 'body' => 'Scout docs']);
        PgsqlExpressionPost::create(['title' => 'Horizon', 'body' => 'Queue dashboard']);

        $this->assertSame(['Laravel Scout', 'Queues'], PgsqlExpressionPost::search('scout')->get()->pluck('title')->all());
    }

    public function test_vector_columns_match_with_a_custom_text_search_config()
    {
        DB::statement('drop text search configuration if exists public.scout_simple');
        DB::statement('create text search configuration public.scout_simple (copy = simple)');
        Schema::table('scout_posts', fn (Blueprint $table) => $table->dropSearchable(['title']));
        Schema::table('scout_posts', fn (Blueprint $table) => $table->searchable(['title'], 'public.scout_simple'));

        PgsqlPost::create(['title' => 'Running fast']);

        // The "english" config would stem the query to "run" and miss the unstemmed "running" lexeme...
        $this->assertSame(['Running fast'], PgsqlPost::search('running')->options(['language' => 'public.scout_simple'])->get()->pluck('title')->all());
    }

    public function test_soft_deleted_and_explicitly_ordered_searches()
    {
        PgsqlPost::create(['title' => 'Scout A', 'body' => 'scout scout scout']);
        PgsqlPost::create(['title' => 'Scout B'])->delete();
        PgsqlPost::create(['title' => 'Scout C']);

        $this->assertSame(['Scout A', 'Scout C'], PgsqlPost::search('scout')->get()->pluck('title')->all());
        $this->assertSame(['Scout B'], PgsqlPost::search('scout')->onlyTrashed()->get()->pluck('title')->all());
        $this->assertSame(['Scout C', 'Scout A'], PgsqlPost::search('scout')->orderBy('title', 'desc')->get()->pluck('title')->all());
    }

    public function test_schema_qualified_tables()
    {
        DB::statement('create schema scout_tenant');

        $this->assertSearchableTableWorks(Schema::connection('pgsql_testing'), 'scout_tenant.scout_posts', new PgsqlTenantPost);
    }

    public function test_prefixed_tables_on_a_named_connection()
    {
        // Any accidental use of the default connection now fails...
        config(['database.default' => 'missing']);

        $this->assertSearchableTableWorks(Schema::connection('pgsql_prefixed'), 'scout_posts', new PgsqlPrefixedPost);
    }

    protected function assertSearchableTableWorks($schema, string $table, Model $model): void
    {
        $schema->create($table, function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('body')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->searchable(['title' => 'A', 'body' => 'D'], 'english', ['title']);
        });

        $model->newQuery()->create(['title' => 'The Godfather']);
        $model->newQuery()->create(['title' => 'Godzilla', 'body' => 'godfather cameo']);

        $this->assertSame(['The Godfather', 'Godzilla'], $model::search('godfather')->get()->pluck('title')->all());
        $this->assertSame(['The Godfather'], $model::search('godfathr')->get()->pluck('title')->all());
        $this->assertSame(1, $model::search('godfathr')->paginate()->total());

        $schema->table($table, fn (Blueprint $table) => $table->dropSearchable(['title']));

        $this->assertFalse($schema->hasColumn($table, 'search_vector'));
    }

    public function test_search_using_matches_related_models_case_insensitively()
    {
        $this->createComments();

        $post = PgsqlPost::create(['title' => 'Laravel Scout']);
        $comment = PgsqlComment::create(['post_id' => $post->id, 'body' => 'Nice']);
        PgsqlComment::create(['post_id' => PgsqlPost::create(['title' => 'Other'])->id, 'body' => 'Meh']);

        $this->assertSame([$comment->id], PgsqlComment::search('SCOUT')->get()->modelKeys());
        $this->assertSame([$comment->id], PgsqlComment::search('nic')->get()->modelKeys());
    }

    public function test_full_text_attributes_can_be_placed_on_the_class()
    {
        $post = PgsqlClassExpressionPost::create(['title' => 'Running fast', 'body' => 'Quick']);
        PgsqlClassExpressionPost::create(['title' => 'Walking', 'body' => 'Slow']);

        $this->assertSame([$post->id], PgsqlClassExpressionPost::search('runs')->get()->modelKeys());
    }

    public function test_related_fields_use_the_related_models_full_text_search()
    {
        $this->createComments();

        $post = PgsqlClassExpressionPost::create(['title' => 'Running fast', 'body' => 'Quick']);
        $comment = PgsqlStemmedComment::create(['post_id' => $post->id, 'body' => 'Nice']);
        PgsqlStemmedComment::create(['post_id' => PgsqlClassExpressionPost::create(['title' => 'Walking'])->id, 'body' => 'Meh']);

        $this->assertSame([$comment->id], PgsqlStemmedComment::search('runs')->get()->modelKeys());
    }

    public function test_related_fields_may_search_a_stored_vector()
    {
        $this->createComments();

        $post = PgsqlPost::create(['title' => 'Running fast']);
        $comment = PgsqlVectorComment::create(['post_id' => $post->id, 'body' => 'Nice']);
        PgsqlVectorComment::create(['post_id' => PgsqlPost::create(['title' => 'Walking'])->id, 'body' => 'Meh']);

        $this->assertSame([$comment->id], PgsqlVectorComment::search('runs')->get()->modelKeys());
    }

    public function test_related_fields_only_blend_trigrams_for_the_searched_column()
    {
        $this->createComments();

        $sql = function ($model) {
            $model::search('scout')->query(function ($query) use (&$sql) {
                $sql = $query->toSql();
            })->get();

            return $sql;
        };

        $this->assertStringNotContainsString('% ?', $sql(PgsqlBlendBodyComment::class));
        $this->assertStringContainsString('"scout_posts"."title" % ?', $sql(PgsqlBlendTitleComment::class));
    }

    public function test_search_using_matches_json_values_case_insensitively()
    {
        $this->createComments();

        $post = PgsqlPost::create(['title' => 'Laravel Scout']);
        $comment = PgsqlJsonComment::create(['post_id' => $post->id, 'body' => 'Nice', 'meta' => ['mood' => 'Happy']]);
        PgsqlJsonComment::create(['post_id' => $post->id, 'body' => 'Meh', 'meta' => ['mood' => 'Grumpy']]);

        $this->assertSame([$comment->id], PgsqlJsonComment::search('HAPP')->get()->modelKeys());
    }

    protected function createComments(): void
    {
        Schema::create('scout_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id');
            $table->string('body');
            $table->jsonb('meta')->nullable();
        });
    }

    protected function indexes(): array
    {
        return collect(DB::select("select indexname, indexdef from pg_indexes where tablename = 'scout_posts' and indexname <> 'scout_posts_pkey' order by indexname"))
            ->pluck('indexdef', 'indexname')
            ->all();
    }
}

class PgsqlPost extends Model
{
    use Searchable, SoftDeletes;

    protected $table = 'scout_posts';

    protected $guarded = [];

    #[SearchUsingFullText(['search_vector'], ['vector' => true, 'trigram' => ['title']])]
    public function toSearchableArray()
    {
        return ['search_vector' => null];
    }
}

class PgsqlExpressionPost extends PgsqlPost
{
    #[SearchUsingFullText(['title', 'body'], ['language' => 'english'])]
    public function toSearchableArray()
    {
        return ['title' => $this->title, 'body' => $this->body];
    }
}

class PgsqlPhrasePost extends PgsqlPost
{
    #[SearchUsingFullText(['search_vector'], ['vector' => true, 'mode' => 'phrase'])]
    public function toSearchableArray()
    {
        return ['search_vector' => null];
    }
}

class PgsqlWebsearchPost extends PgsqlPost
{
    #[SearchUsingFullText(['search_vector'], ['vector' => true, 'mode' => 'websearch'])]
    public function toSearchableArray()
    {
        return ['search_vector' => null];
    }
}

class PgsqlTenantPost extends PgsqlPost
{
    protected $table = 'scout_tenant.scout_posts';
}

class PgsqlSearchPathPost extends PgsqlPost
{
    protected $connection = 'pgsql_tenant';
}

class PgsqlPrefixedPost extends PgsqlPost
{
    protected $connection = 'pgsql_prefixed';
}

#[SearchUsing(['title', 'body'])]
#[SearchUsingFullText(['title', 'body'], ['language' => 'english'])]
class PgsqlClassExpressionPost extends Model
{
    use Searchable;

    protected $table = 'scout_posts';

    protected $guarded = [];
}

#[SearchUsing(['body', 'post.title'])]
class PgsqlComment extends Model
{
    use Searchable;

    public $timestamps = false;

    protected $table = 'scout_comments';

    protected $guarded = [];

    public function post(): BelongsTo
    {
        return $this->belongsTo(static::$postModel, 'post_id');
    }

    public static $postModel = PgsqlPost::class;
}

class PgsqlStemmedComment extends PgsqlComment
{
    public static $postModel = PgsqlClassExpressionPost::class;
}

#[SearchUsing(['meta->mood'])]
class PgsqlJsonComment extends PgsqlComment
{
    protected $casts = ['meta' => 'array'];
}

#[SearchUsing(['body', 'post.search_vector'])]
class PgsqlVectorComment extends PgsqlComment
{
    //
}

#[SearchUsing(['post.body'])]
class PgsqlBlendBodyComment extends PgsqlComment
{
    public static $postModel = PgsqlBlendPost::class;
}

#[SearchUsing(['post.title'])]
class PgsqlBlendTitleComment extends PgsqlComment
{
    public static $postModel = PgsqlBlendPost::class;
}

#[SearchUsingFullText(['body'], ['trigram' => ['title'], 'trigram_mode' => 'blend'])]
class PgsqlBlendPost extends Model
{
    use Searchable;

    protected $table = 'scout_posts';
}
