<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Entity\TodoList as TodoListEntity;
use App\Models\Projection\Tag;
use App\Models\Projection\TodoList;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Reads go through the projections, writes through the entities. The two
 * halves of every method below are the whole point of the architecture.
 */
class TodoListController extends Controller
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    public function index(): View
    {
        // Eloquent, with everything Eloquent gives you: aggregate counts
        // in one query, no N+1, no hand-written SQL.
        $lists = TodoList::query()
            ->withCount([
                'tasks',
                'tasks as open_tasks_count' => fn ($q) => $q->whereIn('status', ['open', 'in_progress']),
            ])
            ->orderBy('archived_at')
            ->orderByDesc('created_at')
            ->get();

        return view('lists.index', ['lists' => $lists]);
    }

    public function show(Request $request, string $slug): View
    {
        $list = TodoList::query()->where('slug', $slug)->firstOrFail();

        // Anything but a known status (an array included) means no filter.
        $filter = $request->query('stav');
        $filter = in_array($filter, ['open', 'in_progress', 'done'], true) ? $filter : '';

        $tasks = $list->tasks()
            ->with('tags')
            ->when($filter !== '', fn ($q) => $q->where('status', $filter))
            // no ->orderBy() here: the entity declares #[ORM\OrderBy] and the
            // generated relation carries it, so both sides sort the same way
            // without the controller remembering to
            ->get();

        return view('lists.show', [
            'list' => $list,
            'tasks' => $tasks,
            'tags' => Tag::query()->orderBy('name')->get(),
            'filter' => $filter,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $name = $request->validate([
            'name' => ['required', 'string', 'max:120'],
        ], [
            'name.required' => 'Názov zoznamu nemôže byť prázdny.',
            'name.max' => 'Názov zoznamu môže mať najviac :max znakov.',
            'name.string' => 'Názov zoznamu musí byť text.',
        ])['name'];

        // Transliteration can make a slug longer than the name it came from.
        $slug = rtrim(Str::substr(Str::slug($name), 0, 140), '-') ?: Str::random(8);

        // The slug is the list's URL and a unique column; a second list of
        // the same name would otherwise end as a constraint violation.
        if (TodoList::query()->where('slug', $slug)->exists()) {
            throw ValidationException::withMessages([
                'name' => 'Zoznam s takým názvom už existuje.',
            ]);
        }

        $entity = new TodoListEntity($name, $slug);

        $this->em->persist($entity);
        $this->em->flush();

        return to_route('lists.show', $entity->slug());
    }

    public function archive(int $id): RedirectResponse
    {
        $list = $this->em->find(TodoListEntity::class, $id);
        abort_if($list === null, 404);

        try {
            $list->archive();
        } catch (DomainException $e) {
            // The rule lives in the entity; the controller only reports it.
            return back()->with('error', $e->getMessage());
        }

        $this->em->flush();

        return back()->with('status', 'Zoznam archivovaný.');
    }

    public function restore(int $id): RedirectResponse
    {
        $list = $this->em->find(TodoListEntity::class, $id);
        abort_if($list === null, 404);

        $list->restore();
        $this->em->flush();

        return back()->with('status', 'Zoznam obnovený.');
    }

    public function destroy(int $id): RedirectResponse
    {
        $list = $this->em->find(TodoListEntity::class, $id);
        abort_if($list === null, 404);

        $this->em->remove($list);
        $this->em->flush();

        return to_route('lists.index')->with('status', 'Zoznam zmazaný.');
    }
}
