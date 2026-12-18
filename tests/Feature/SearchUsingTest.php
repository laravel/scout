<?php

namespace Laravel\Scout\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Scout\Attributes\SearchUsing;
use Laravel\Scout\Tests\Fixtures\BookmarkInheritingClassPrefix;
use Laravel\Scout\Tests\Fixtures\BookmarkWithClassPrefix;
use Laravel\Scout\Tests\Fixtures\BookmarkWithNestedSearchUsing;
use Laravel\Scout\Tests\Fixtures\BookmarkWithRelatedJson;
use Laravel\Scout\Tests\Fixtures\BookmarkWithSearchUsing;
use Laravel\Scout\Tests\Fixtures\ChirpWithSearchUsing;
use Laravel\Scout\Tests\Fixtures\NoteWithoutCast;
use Laravel\Scout\Tests\Fixtures\NoteWithSearchUsing;
use Laravel\Scout\Tests\Fixtures\SearchableModel;
use Orchestra\Testbench\Concerns\WithLaravelMigrations;
use Orchestra\Testbench\Concerns\WithWorkbench;
use Orchestra\Testbench\TestCase;
use Workbench\Database\Factories\BookmarkFactory;
use Workbench\Database\Factories\ChirpFactory;

class SearchUsingTest extends TestCase
{
    use LazilyRefreshDatabase, WithLaravelMigrations, WithWorkbench;

    protected function defineEnvironment($app)
    {
        $app->make('config')->set('scout.driver', 'database');
    }

    public function test_the_database_engine_searches_the_columns_of_a_related_model()
    {
        $laravel = ChirpFactory::new()->create(['content' => 'Laravel 13 is out']);
        $other = ChirpFactory::new()->create(['content' => 'Lunch time']);
        $bookmark = BookmarkFactory::new()->create(['chirp_id' => $laravel->id, 'label' => 'news']);
        BookmarkFactory::new()->create(['chirp_id' => $other->id, 'label' => 'food']);

        $this->assertSame([$bookmark->id], BookmarkWithSearchUsing::search('laravel')->get()->modelKeys());
        $this->assertSame([$bookmark->id], BookmarkWithSearchUsing::search('news')->get()->modelKeys());
    }

    public function test_the_database_engine_searches_through_a_has_many_relationship()
    {
        $chirp = ChirpFactory::new()->create(['content' => 'Hello']);
        ChirpFactory::new()->create(['content' => 'Goodbye']);
        BookmarkFactory::new()->create(['chirp_id' => $chirp->id, 'label' => 'favorite']);

        $this->assertSame([$chirp->id], ChirpWithSearchUsing::search('favor')->get()->modelKeys());
    }

    public function test_the_database_engine_takes_its_columns_from_the_attribute()
    {
        BookmarkWithSearchUsing::search('laravel')->query(function ($builder) {
            $this->assertSame(
                'select * from "bookmarks" where ("bookmarks"."label" like ? or exists (select * from "chirps" where "bookmarks"."chirp_id" = "chirps"."id" and ("chirps"."content" like ?)))',
                $builder->toSql(),
            );
        })->get();
    }

    public function test_the_searchable_array_holds_the_values_of_the_searchable_fields()
    {
        $chirp = ChirpFactory::new()->create(['content' => 'Hello']);
        $bookmark = BookmarkFactory::new()->create(['chirp_id' => $chirp->id, 'label' => 'greeting']);
        BookmarkFactory::new()->create(['chirp_id' => $chirp->id, 'label' => 'saved']);

        $this->assertSame(
            ['label' => 'greeting', 'chirp' => ['content' => 'Hello']],
            BookmarkWithSearchUsing::find($bookmark->id)->toSearchableArray(),
        );
        $this->assertSame(
            ['content' => 'Hello', 'bookmarks' => ['label' => ['greeting', 'saved']]],
            ChirpWithSearchUsing::find($chirp->id)->toSearchableArray(),
        );
    }

    public function test_the_related_models_are_loaded_before_indexing()
    {
        BookmarkFactory::new()->count(2)->create();

        $bookmarks = BookmarkWithSearchUsing::all();
        $bookmarks->first()->makeSearchableUsing($bookmarks);

        $this->assertSame(['chirp'], (new BookmarkWithSearchUsing)->searchableRelations());
        $this->assertTrue($bookmarks->every(fn ($bookmark) => $bookmark->relationLoaded('chirp')));
    }

    public function test_a_model_without_the_attribute_is_indexed_as_before()
    {
        $this->assertNull((new SearchableModel)->searchableFields());
    }

    public function test_the_prefix_attribute_can_be_placed_on_the_class()
    {
        $chirp = ChirpFactory::new()->create(['content' => 'Laravel 13 is out']);
        $bookmark = BookmarkFactory::new()->create(['chirp_id' => $chirp->id, 'label' => 'news']);

        $this->assertSame([$bookmark->id], BookmarkWithClassPrefix::search('new')->get()->modelKeys());
        $this->assertSame([$bookmark->id], BookmarkWithClassPrefix::search('laravel')->get()->modelKeys());
        $this->assertSame([], BookmarkWithClassPrefix::search('ews')->get()->modelKeys());
        $this->assertSame([], BookmarkWithClassPrefix::search('13')->get()->modelKeys());
    }

    public function test_the_prefix_attribute_is_inherited_from_a_parent_class()
    {
        $chirp = ChirpFactory::new()->create(['content' => 'Laravel 13 is out']);
        BookmarkFactory::new()->create(['chirp_id' => $chirp->id, 'label' => 'news']);

        $this->assertSame([], BookmarkInheritingClassPrefix::search('ews')->get()->modelKeys());
        $this->assertCount(1, BookmarkInheritingClassPrefix::search('new')->get());
    }

    public function test_the_class_attributes_are_resolved_once_per_model()
    {
        $attribute = BookmarkInheritingClassPrefix::resolveSearchAttribute(SearchUsing::class);

        $this->assertSame(['label', 'chirp.content'], $attribute->fields);
        $this->assertSame($attribute, BookmarkInheritingClassPrefix::resolveSearchAttribute(SearchUsing::class));
        $this->assertNull(SearchableModel::resolveSearchAttribute(SearchUsing::class));
    }

    public function test_the_collection_engine_searches_the_related_values()
    {
        config(['scout.driver' => 'collection']);

        $chirp = ChirpFactory::new()->create(['content' => 'Laravel 13 is out']);
        $bookmark = BookmarkFactory::new()->create(['chirp_id' => $chirp->id, 'label' => 'news']);
        BookmarkFactory::new()->create(['label' => 'food']);

        $this->assertSame([$bookmark->id], BookmarkWithSearchUsing::search('laravel')->get()->modelKeys());
    }

    public function test_fields_may_reach_through_nested_relationships()
    {
        $chirp = ChirpFactory::new()->create();
        $news = BookmarkFactory::new()->create(['chirp_id' => $chirp->id, 'label' => 'news']);
        $saved = BookmarkFactory::new()->create(['chirp_id' => $chirp->id, 'label' => 'saved']);
        BookmarkFactory::new()->create(['label' => 'food']);

        $this->assertEqualsCanonicalizing([$news->id, $saved->id], BookmarkWithNestedSearchUsing::search('saved')->get()->modelKeys());
        $this->assertSame(
            ['label' => 'news', 'chirp' => ['bookmarks' => ['label' => ['news', 'saved']]]],
            BookmarkWithNestedSearchUsing::find($news->id)->toSearchableArray(),
        );
        $this->assertSame(['chirp.bookmarks'], (new BookmarkWithNestedSearchUsing)->searchableRelations());
    }

    public function test_fields_may_read_a_value_inside_a_json_column()
    {
        $this->createNotes();

        $note = NoteWithSearchUsing::create(['meta' => ['title' => 'Release notes']]);
        NoteWithSearchUsing::create(['meta' => ['title' => 'Groceries']]);

        $this->assertSame([$note->id], NoteWithSearchUsing::search('release')->get()->modelKeys());
        $this->assertSame(['meta' => ['title' => 'Release notes'], 'chirp' => ['content' => null]], $note->toSearchableArray());
        $this->assertSame('Release notes', NoteWithoutCast::find($note->id)->toSearchableArray()['meta']['title']);
    }

    public function test_fields_may_read_a_json_value_on_a_related_model()
    {
        $this->createNotes();

        $chirp = ChirpFactory::new()->create();
        $bookmark = BookmarkFactory::new()->create(['chirp_id' => $chirp->id, 'label' => 'news']);
        BookmarkFactory::new()->create(['label' => 'food']);
        NoteWithSearchUsing::create(['chirp_id' => $chirp->id, 'meta' => ['author' => ['name' => 'Taylor']]]);

        $this->assertSame([$bookmark->id], BookmarkWithRelatedJson::search('taylor')->get()->modelKeys());
        $this->assertSame(
            ['label' => 'news', 'note' => ['meta' => ['author' => ['name' => 'Taylor']]]],
            BookmarkWithRelatedJson::find($bookmark->id)->toSearchableArray(),
        );
        $this->assertSame(['note'], (new BookmarkWithRelatedJson)->searchableRelations());
    }

    public function test_the_collection_engine_searches_json_values()
    {
        config(['scout.driver' => 'collection']);
        $this->createNotes();

        $note = NoteWithSearchUsing::create(['meta' => ['title' => 'Release notes']]);
        NoteWithSearchUsing::create(['meta' => ['title' => 'Groceries']]);

        $this->assertSame([$note->id], NoteWithSearchUsing::search('release')->get()->modelKeys());
    }

    protected function createNotes(): void
    {
        Schema::create('notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chirp_id')->nullable();
            $table->json('meta');
        });
    }
}
