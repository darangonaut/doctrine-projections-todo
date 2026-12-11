# Úlohy — demo pre `laravel-doctrine-projections`

Malá todo aplikácia, ktorá existuje na jediný účel: ukázať, že
[`darangonaut/laravel-doctrine-projections`](https://github.com/darangonaut/laravel-doctrine-projections)
funguje na zelenej lúke. Balík sa ťahá z Packagistu ako každá iná
závislosť — nič tu nie je nalinkované na lokálny adresár.

> Balík: [darangonaut/laravel-doctrine-projections](https://packagist.org/packages/darangonaut/laravel-doctrine-projections)

**Zápis ide cez Doctrine entity, čítanie cez generované Eloquent projekcie.**

```php
// zápis — invarianty sú v entite
$list->addTask('Zaliať kvety', Priority::High);
$em->flush();

// čítanie — Eloquent so všetkým, čo naň patrí
TodoList::withCount('tasks')->orderBy('archived_at')->get();

// a toto vyhodí ReadOnlyProjection
Task::query()->update(['status' => 'done']);
```

## Spustenie

Potrebuje **PHP 8.4+**. Doctrine tu beží s natívnymi lazy objektmi
(`enableNativeLazyObjects(true)`), ktoré sú až v PHP 8.4, a rovnako
PHP 8.4 vyžaduje Symfony 8, z ktorého je `symfony/cache`.

```bash
composer install
npm install && npm run build
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed
php artisan doctrine:projections
php artisan serve
```

Migrácia `create_todo_schema` **nebola písaná ručne** — vygeneroval ju
`php artisan doctrine:diff` z mapovania.

CSS je Tailwind 4 cez Vite (`resources/css/app.css`, v šablóne `@vite`),
preto `npm run build`; pri úpravách šablón stačí `npm run dev`. Testy build
nepotrebujú (`withoutVite()` v `tests/TestCase.php`).

## Doména

Tri entity v `app/Models/Entity`, tri pravidlá, ktoré sa oplatí mať na
jednom mieste:

| Pravidlo | Kde žije |
|---|---|
| Úloha vzniká len cez `TodoList::addTask()`, ktorý jej pridelí poradie | `TodoList` |
| Zoznam sa nedá archivovať, kým má otvorené úlohy | `TodoList::archive()` |
| `status` a `completed_at` sú jeden fakt v dvoch stĺpcoch, hýbu sa spolu | `Task::complete()` / `reopen()` |

Controller ich nekontroluje — len chytí `DomainException` a zobrazí ju.
Preto platia rovnako pre formulár, seeder aj čokoľvek dopísané neskôr.
Controller validuje len tvar vstupu (dĺžky podľa stĺpcov, formát dátumu,
známa priorita, číselné id), aby preklep vo formulári nebol 500.

## Čo z balíka je otestované

`app/Models/Projection` je **build output**, nie zdroják — generuje sa
z mapovania a prepisuje sa pri každom behu.

| Suita | Čo dokazuje |
|---|---|
| `Unit/DomainRulesTest` | doménové pravidlá bežia **bez Laravelu a bez databázy** — entity nevedia, že nejaká existuje |
| `Feature/WritingThroughDoctrineTest` | čo zapíše Doctrine, prečíta projekcia — vrátane oboch enumov, one-to-many aj many-to-many |
| `Feature/ProjectionsRefuseWritesTest` | `save`, `update`, `delete`, `create`, `insert`, `upsert`, `touch`, `attach`/`detach`/`sync`/`toggle` — každý odmietnutý a riadok po pokuse skontrolovaný |
| `Feature/SharedConnectionTest` | Doctrine a Eloquent držia **ten istý PDO handle**, takže `DB::transaction()` vie odrolovať `flush()` |
| `Feature/ProjectionsStayInSyncTest` | `--check` a `doctrine:diff --dry` chytia entitu, ktorá sa rozišla s projekciou alebo so schémou |
| `Feature/PagesTest` | stránky, filter, formuláre, prístupné názvy polí a odmietnuté pravidlo ako flash hláška |
| `Feature/ValidationTest` | zlý vstup z formulára (prázdny, pridlhý, zlý dátum, nečíselné id…) je validačná chyba alebo 404, nie 500 |

```bash
php artisan test     # 69 testov
```

### Prečo je `SharedConnectionTest` dôležitý

Testy bežia na `DB_DATABASE=:memory:`. Keby sa Doctrine zapájalo tak, ako
sa to ponúka samo — prečítať `config('database.connections.sqlite')` a
podať to `DriverManager`u — dostalo by **vlastnú prázdnu in-memory
databázu** a celý zvyšok suity by padol. `SharedPdoDriver` z balíka mu
namiesto toho podá to isté PDO, ktoré už otvoril Laravel.

Zapojenie je celé v `app/Providers/DoctrineServiceProvider.php`; balík
schválne nerobí nič z toho sám, len si vypýta `EntityManagerInterface`
z kontajnera.
