# Admin interfaces — Filament 5 in plugins

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26).

Magna's admin panel is Filament 5. Plugins contribute to it through
capability contracts on the entry class — never by registering panels or
providers of their own:

```php
use Magna\Admin\Nav\NavGroup;
use Magna\Admin\Nav\NavItem;
use Magna\Contracts\RegistersAdminNavigation;
use Magna\Contracts\RegistersAdminResources;
use Magna\Contracts\RegistersDashboardWidgets;
use Magna\Contracts\RegistersSettingsPages;
use Magna\Plugins\Plugin;

class BlogPlugin extends Plugin implements
    RegistersAdminResources,
    RegistersAdminNavigation,
    RegistersDashboardWidgets,
    RegistersSettingsPages
{
    /** @return list<class-string> */
    public function adminResources(): array
    {
        return [Filament\PostResource::class, Filament\CategoryResource::class];
    }

    public function adminNavigation(): NavGroup
    {
        return NavGroup::make('Blog', 'heroicon-o-book-open')->items([
            NavItem::resource(Filament\PostResource::class),
            NavItem::page('Import', 'filament.admin.pages.blog-import')
                ->can('blog.posts.manage'),
        ]);
    }
}
```

## Rules

- Filament resources live under the plugin's own namespace
  (`Acme\Blog\Filament\`), standard Filament 5 API (check the installed
  Filament major before using version-specific syntax).
- Navigation visibility: gate `NavItem`s with `->can('permission.string')`
  using manifest permissions. Do not rely on Filament's own policy
  resolution — Magna authorizes by permission strings.
- Resource authorization: check the permission in the resource's
  access methods, same `Gate::authorize`/`Gate::allows` idiom as controllers.
- Settings screens: implement `RegistersSettingsPages` and back the values
  with a typed `Settings` class (database-backed, encrypted fields via
  `#[Secret]`) rather than a config file. Admins edit at runtime; config
  cannot do that.
- Dashboard widgets via `RegistersDashboardWidgets`; keep queries cached or
  cheap — the dashboard renders them all.
- Filament page/resource classes are UI orchestrators. Business logic they
  trigger belongs in services the page calls, not in the page class; pages
  are the one category allowed to grow larger, but extract collaborators
  rather than inlining domain logic.
