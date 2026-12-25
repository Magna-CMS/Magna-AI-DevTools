<?php

declare(strict_types=1);

namespace Acme\Events;

use Acme\Events\Console\PruneEventsCommand;
use Acme\Events\Filament\Resources\EventResource;
use Acme\Events\Models\Registration;
use Acme\Events\SiteKit\EventsSection;
use Illuminate\Contracts\Auth\Authenticatable;
use Magna\Admin\Nav\NavGroup;
use Magna\Admin\Nav\NavItem;
use Magna\Contracts\HandlesPersonalData;
use Magna\Contracts\RegistersAdminNavigation;
use Magna\Contracts\RegistersCommands;
use Magna\Contracts\RegistersSiteKitSections;
use Magna\Plugins\Plugin;

/**
 * Entry class named by magna.json "entry". Each capability is opted into by
 * implementing a contract; core detects them with instanceof.
 *
 * The constructor belongs to the base class (app, basePath, manifest): do not
 * override it with a different signature.
 */
final class EventsPlugin extends Plugin implements HandlesPersonalData, RegistersAdminNavigation, RegistersCommands, RegistersSiteKitSections
{
    // register() runs before any plugin's boot(): bind and merge config here.
    public function register(): void
    {
        // Path is relative to the plugin root.
        $this->mergeConfigFrom('config/events.php', 'events');
    }

    public function boot(): void
    {
        $this->loadViewsFrom('resources/views', 'events');
    }

    public function adminNavigation(): NavGroup
    {
        // items() returns a clone, so chain it. can() only hides the link:
        // the resource itself must still authorize access.
        // NavItem::resource() labels the link with the class basename
        // ("EventResource"); use NavItem::page($label, $route) for a custom label.
        return NavGroup::make('Events', 'heroicon-o-calendar')->items([
            NavItem::resource(EventResource::class)->can('events.events.view'),
        ]);
    }

    /**
     * @return list<class-string>
     */
    public function commands(): array
    {
        return [PruneEventsCommand::class];
    }

    /**
     * Required for any plugin storing personal data, or privacy erasure is
     * incomplete. Key rows by getAuthIdentifier(), not by a core model class.
     *
     * @return array<string, mixed>
     */
    public function exportPersonalData(Authenticatable $user): array
    {
        return [
            'registrations' => Registration::query()
                ->where('user_id', $user->getAuthIdentifier())
                ->get()
                ->toArray(),
        ];
    }

    public function erasePersonalData(Authenticatable $user): void
    {
        Registration::query()->where('user_id', $user->getAuthIdentifier())->delete();
    }

    public function siteKitSections(): array
    {
        return [new EventsSection];
    }
}
