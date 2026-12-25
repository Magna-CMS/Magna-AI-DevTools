<?php

declare(strict_types=1);

namespace Acme\Events\SiteKit;

use Acme\Events\Models\Event;
use Magna\Contracts\RemovesSiteKitRows;
use Magna\Contracts\SiteKitSection;

/**
 * Carries events in a site kit. Event is a fictional Eloquent model with
 * slug, title, summary and updated_by columns and a registrations() relation.
 *
 * Rows are matched by slug, never by id: ids differ between environments.
 */
final class EventsSection implements RemovesSiteKitRows, SiteKitSection
{
    // The colon is mandatory: it namespaces plugin keys inside the kit.
    public function key(): string
    {
        return 'events:event';
    }

    public function export(): array
    {
        // Stable order, so two exports of the same site are byte-identical.
        return Event::query()->orderBy('slug')->get()
            ->map(fn (Event $event): array => $this->row($event))
            ->values()
            ->all();
    }

    // Read-only: must not write anything.
    public function diff(array $rows): array
    {
        $local = array_column($this->export(), null, 'slug');
        $added = $changed = $seen = [];

        foreach ($rows as $row) {
            $row = $this->normalise($row);

            if ($row === null) {
                continue;
            }

            $slug = $row['slug'];
            $seen[] = $slug;

            if (! isset($local[$slug])) {
                $added[] = $slug;
            } elseif ($local[$slug] !== $row) {
                $changed[] = $slug;
            }
        }

        $localOnly = array_map('strval', array_values(array_diff(array_keys($local), $seen)));

        return ['added' => $added, 'changed' => $changed, 'localOnly' => $localOnly];
    }

    // Upsert inside the kit's transaction. A kit is a hand-editable file:
    // skip bad rows; let real failures throw so the whole kit rolls back.
    public function apply(array $rows, ?string $actorId = null): int
    {
        $written = 0;

        foreach ($rows as $row) {
            $row = $this->normalise($row);

            if ($row === null) {
                continue;
            }

            $event = Event::query()->firstOrNew(['slug' => $row['slug']]);
            $event->title = $row['title'];
            $event->summary = $row['summary'];

            // $actorId is null when no user is behind the apply.
            if ($actorId !== null) {
                $event->updated_by = $actorId;
            }

            $event->save();
            $written++;
        }

        return $written;
    }

    // A reason to keep an otherwise untouched row, or null if removable.
    public function keep(array $row): ?string
    {
        $event = $this->find($row);

        return $event !== null && $event->registrations()->exists()
            ? 'Event has registrations.'
            : null;
    }

    public function remove(array $rows, ?string $actorId = null): int
    {
        $removed = 0;

        foreach ($rows as $row) {
            $event = $this->find($row);

            if ($event === null || $this->keep($row) !== null) {
                continue;
            }

            $event->delete();
            $removed++;
        }

        return $removed;
    }

    /** @param array<string, mixed> $row */
    private function find(array $row): ?Event
    {
        $slug = $row['slug'] ?? null;

        return is_string($slug) ? Event::query()->where('slug', $slug)->first() : null;
    }

    /** @return array{slug: string, title: string, summary: string|null} */
    private function row(Event $event): array
    {
        return ['slug' => $event->slug, 'title' => $event->title, 'summary' => $event->summary];
    }

    /** @return array{slug: string, title: string, summary: string|null}|null */
    private function normalise(mixed $row): ?array
    {
        if (! is_array($row)) {
            return null;
        }

        $slug = $row['slug'] ?? null;
        $title = $row['title'] ?? null;
        $summary = $row['summary'] ?? null;

        if (! is_string($slug) || $slug === '' || ! is_string($title) || $title === '') {
            return null;
        }

        if ($summary !== null && ! is_string($summary)) {
            return null;
        }

        return ['slug' => $slug, 'title' => $title, 'summary' => $summary];
    }
}
