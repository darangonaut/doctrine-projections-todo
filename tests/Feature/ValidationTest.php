<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Entity\Priority;
use App\Models\Entity\TodoList as TodoListEntity;
use App\Models\Projection\Tag;
use App\Models\Projection\Task;
use App\Models\Projection\TodoList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Bad form input is the user's mistake, not the server's: every case below
 * used to end as a 500 (an uncaught DomainException, a DateMalformed
 * exception, a TypeError or a constraint violation) and must now come back
 * as a validation error with nothing written.
 */
final class ValidationTest extends TestCase
{
    use RefreshDatabase;

    private function seedList(): TodoListEntity
    {
        $list = new TodoListEntity('Domácnosť', 'domacnost');
        $list->addTask('Vymeniť žiarovku', Priority::Low);

        $this->em()->persist($list);
        $this->em()->flush();
        $this->forget();

        return $list;
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function badListNames(): iterable
    {
        yield 'missing' => [[]];
        yield 'empty' => [['name' => '']];
        yield 'whitespace' => [['name' => '   ']];
        yield 'too long' => [['name' => str_repeat('a', 121)]];
        yield 'array' => [['name' => ['a']]];
    }

    #[Test]
    #[DataProvider('badListNames')]
    public function a_list_with_a_bad_name_is_refused(array $input): void
    {
        $this->from('/')->post('/zoznamy', $input)
            ->assertRedirect('/')
            ->assertSessionHasErrors('name');

        self::assertSame(0, TodoList::query()->count());
    }

    #[Test]
    public function a_second_list_with_the_same_slug_is_refused(): void
    {
        $this->seedList();

        $this->from('/')->post('/zoznamy', ['name' => 'Domácnosť'])
            ->assertRedirect('/')
            ->assertSessionHasErrors(['name' => 'Zoznam s takým názvom už existuje.']);

        self::assertSame(1, TodoList::query()->count());
    }

    #[Test]
    public function a_slug_longer_than_its_column_is_cut_to_fit(): void
    {
        // 'щ' transliterates to four letters, so 120 of them would make a
        // 480-character slug for a 140-character column
        $this->post('/zoznamy', ['name' => str_repeat('щ', 120)])->assertRedirect();

        self::assertLessThanOrEqual(140, strlen(TodoList::query()->firstOrFail()->slug));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function badTasks(): iterable
    {
        yield 'missing title' => [[], 'title'];
        yield 'empty title' => [['title' => ''], 'title'];
        yield 'whitespace title' => [['title' => '   '], 'title'];
        yield 'too long title' => [['title' => str_repeat('a', 201)], 'title'];
        yield 'array title' => [['title' => ['a']], 'title'];
        yield 'unknown priority' => [['title' => 'Ok', 'priority' => 9], 'priority'];
        yield 'text priority' => [['title' => 'Ok', 'priority' => 'high'], 'priority'];
        yield 'garbage due date' => [['title' => 'Ok', 'due_on' => 'zajtra'], 'due_on'];
        yield 'impossible due date' => [['title' => 'Ok', 'due_on' => '2026-02-31'], 'due_on'];
    }

    #[Test]
    #[DataProvider('badTasks')]
    public function a_task_with_bad_input_is_refused(array $input, string $field): void
    {
        $list = $this->seedList();

        $this->from('/zoznamy/domacnost')->post("/zoznamy/{$list->id()}/ulohy", $input)
            ->assertRedirect('/zoznamy/domacnost')
            ->assertSessionHasErrors($field);

        self::assertSame(1, Task::query()->count());
    }

    #[Test]
    public function a_valid_task_with_a_due_date_is_still_accepted(): void
    {
        $list = $this->seedList();

        $this->post("/zoznamy/{$list->id()}/ulohy", ['title' => 'Ok', 'priority' => '1', 'due_on' => '2026-12-24'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $task = Task::query()->where('title', 'Ok')->firstOrFail();
        self::assertSame(Priority::Low, $task->priority);
        self::assertSame('2026-12-24', $task->due_on->format('Y-m-d'));
    }

    #[Test]
    public function a_tag_that_is_too_long_is_refused(): void
    {
        $this->seedList();
        $task = Task::query()->firstOrFail();

        $this->post("/ulohy/{$task->id}/stitok", ['tag' => str_repeat('a', 61)])
            ->assertSessionHasErrors('tag');

        self::assertSame(0, Tag::query()->count());
    }

    #[Test]
    public function a_tag_slug_longer_than_its_column_is_cut_to_fit(): void
    {
        $this->seedList();
        $task = Task::query()->firstOrFail();

        $this->post("/ulohy/{$task->id}/stitok", ['tag' => str_repeat('щ', 60)])
            ->assertSessionHasNoErrors();

        self::assertLessThanOrEqual(80, strlen(Tag::query()->firstOrFail()->slug));
    }

    /** @return iterable<string, array{string, string}> */
    public static function badIds(): iterable
    {
        yield 'text list id' => ['post', '/zoznamy/abc/ulohy'];
        yield 'huge list id' => ['post', '/zoznamy/99999999999999999999999/ulohy'];
        yield 'text archive id' => ['patch', '/zoznamy/abc/archivovat'];
        yield 'text task id' => ['patch', '/ulohy/abc/complete'];
        yield 'negative task id' => ['delete', '/ulohy/-1'];
        yield 'text tag id' => ['delete', '/ulohy/1/stitok/abc'];
        yield 'missing task' => ['delete', '/ulohy/12345'];
    }

    #[Test]
    #[DataProvider('badIds')]
    public function a_bad_or_unknown_id_is_a_404(string $method, string $uri): void
    {
        $this->{$method}($uri, ['title' => 'Ok'])->assertNotFound();
    }

    #[Test]
    public function an_unknown_or_malformed_filter_shows_everything(): void
    {
        $this->seedList();

        $this->get('/zoznamy/domacnost?stav=nieco')->assertOk()->assertSee('Vymeniť žiarovku');
        $this->get('/zoznamy/domacnost?stav[]=done')->assertOk()->assertSee('Vymeniť žiarovku');
    }

    #[Test]
    public function validation_errors_are_shown_on_the_page(): void
    {
        $this->seedList();

        $this->followingRedirects()
            ->from('/zoznamy/domacnost')
            ->post('/zoznamy/1/ulohy', ['title' => str_repeat('a', 201)])
            ->assertOk()
            ->assertSee('Názov úlohy môže mať najviac 200 znakov.');
    }
}
