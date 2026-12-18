<?php

namespace Laravel\Scout\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Scout\Tests\Fixtures\BookmarkWithAliases;
use Laravel\Scout\Tests\Fixtures\BookmarkWithPrefixedAlias;
use Laravel\Scout\Tests\Fixtures\ChirpWithAliases;
use Laravel\Scout\Tests\Fixtures\NoteWithAliases;
use Orchestra\Testbench\Concerns\WithLaravelMigrations;
use Orchestra\Testbench\Concerns\WithWorkbench;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Workbench\Database\Factories\BookmarkFactory;
use Workbench\Database\Factories\ChirpFactory;

class SearchUsingAliasesTest extends TestCase
{
    use LazilyRefreshDatabase, WithLaravelMigrations, WithWorkbench;

    protected function defineEnvironment($app)
    {
        $app->make('config')->set('scout.driver', 'database');
    }

    public function test_an_aliased_field_is_indexed_flat_under_its_alias()
    {
        $chirp = ChirpFactory::new()->create(['content' => 'Laravel 13 is out']);
        $bookmark = BookmarkFactory::new()->create(['chirp_id' => $chirp->id, 'label' => 'news']);
        BookmarkFactory::new()->create(['chirp_id' => $chirp->id, 'label' => 'saved']);

        $this->assertSame(['label' => 'news', 'chirp' => 'Laravel 13 is out'], BookmarkWithAliases::find($bookmark->id)->toSearchableArray());
        $this->assertSame(['content' => 'Laravel 13 is out', 'labels' => ['news', 'saved']], ChirpWithAliases::find($chirp->id)->toSearchableArray());
        $this->assertSame(['chirp'], (new BookmarkWithAliases)->searchableRelations());
        $this->assertSame(['label', 'chirp.content'], (new BookmarkWithAliases)->searchableFields());
    }

    public static function engines(): array
    {
        return ['database' => ['database'], 'collection' => ['collection']];
    }

    #[DataProvider('engines')]
    public function test_a_where_clause_on_an_alias_constrains_the_related_column($driver)
    {
        config(['scout.driver' => $driver]);

        $laravel = BookmarkFactory::new()->create(['chirp_id' => ChirpFactory::new()->create(['content' => 'Laravel 13 is out'])->id]);
        $lunch = BookmarkFactory::new()->create(['chirp_id' => ChirpFactory::new()->create(['content' => 'Lunch time'])->id]);

        $this->assertSame([$laravel->id], BookmarkWithAliases::search('')->where('chirp', 'Laravel 13 is out')->get()->modelKeys());
        $this->assertSame([$lunch->id], BookmarkWithAliases::search('')->where('chirp', '!=', 'Laravel 13 is out')->get()->modelKeys());
        $this->assertSame([$lunch->id], BookmarkWithAliases::search('')->whereIn('chirp', ['Lunch time'])->get()->modelKeys());
        $this->assertSame([$laravel->id], BookmarkWithAliases::search('')->whereNotIn('chirp', ['Lunch time'])->get()->modelKeys());
    }

    #[DataProvider('engines')]
    public function test_a_negated_where_clause_on_a_many_alias_excludes_a_model_with_any_match($driver)
    {
        config(['scout.driver' => $driver]);

        $news = ChirpFactory::new()->create();
        $quiet = ChirpFactory::new()->create();
        BookmarkFactory::new()->create(['chirp_id' => $news->id, 'label' => 'news']);
        BookmarkFactory::new()->create(['chirp_id' => $news->id, 'label' => 'saved']);
        BookmarkFactory::new()->create(['chirp_id' => $quiet->id, 'label' => 'saved']);

        $this->assertSame([$news->id], ChirpWithAliases::search('')->where('labels', 'news')->get()->modelKeys());
        $this->assertSame([$quiet->id], ChirpWithAliases::search('')->whereNotIn('labels', ['news'])->get()->modelKeys());
        $this->assertSame([$quiet->id], ChirpWithAliases::search('')->where('labels', '!=', 'news')->get()->modelKeys());
    }

    #[DataProvider('engines')]
    public function test_a_where_clause_on_an_alias_constrains_a_json_path($driver)
    {
        config(['scout.driver' => $driver]);

        Schema::create('notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chirp_id')->nullable();
            $table->json('meta');
        });

        $release = NoteWithAliases::create(['meta' => ['title' => 'Release notes']]);
        NoteWithAliases::create(['meta' => ['title' => 'Groceries']]);

        $this->assertSame(['title' => 'Release notes'], $release->toSearchableArray());
        $this->assertSame([$release->id], NoteWithAliases::search('')->where('title', 'Release notes')->get()->modelKeys());
        $this->assertSame([$release->id], NoteWithAliases::search('release')->get()->modelKeys());
    }

    public function test_an_alias_may_name_a_prefix_column()
    {
        $bookmark = BookmarkFactory::new()->create(['chirp_id' => ChirpFactory::new()->create(['content' => 'Laravel 13 is out'])->id, 'label' => 'news']);

        $this->assertSame([$bookmark->id], BookmarkWithPrefixedAlias::search('laravel')->get()->modelKeys());
        $this->assertSame([], BookmarkWithPrefixedAlias::search('aravel')->get()->modelKeys());
    }

    public function test_a_field_that_is_not_an_alias_is_constrained_as_before()
    {
        $bookmark = BookmarkFactory::new()->create(['label' => 'news']);
        BookmarkFactory::new()->create(['label' => 'food']);

        $this->assertSame([$bookmark->id], BookmarkWithAliases::search('')->where('label', 'news')->get()->modelKeys());
    }
}
