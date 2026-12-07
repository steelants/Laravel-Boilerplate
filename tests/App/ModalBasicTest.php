<?php

/*
 * Kopiruje se do aplikace (tests/Feature/Boilerplate) pri upgradu podle docs/updates/upgrade-3_2.md,
 * proto pouziva Tests\TestCase jako testy z make:crud.
 * V package je Tests\TestCase alias na testbench TestCase (tests/Pest.php).
 */

namespace SteelAnts\LaravelBoilerplate\Tests\App;

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Livewire\Component;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Livewire\LivewireServiceProvider;
use SteelAnts\LaravelBoilerplate\Attributes\AllowInModal;
use SteelAnts\LaravelBoilerplate\BoilerplateServiceProvider;
use SteelAnts\LaravelBoilerplate\Livewire\Modal\Basic;

uses(\Tests\TestCase::class);

#[AllowInModal(asGuest: true)]
class ModalGuestContent extends Component
{
    public function render()
    {
        return '<div>guest content</div>';
    }
}

// Pozicni zapis zamerne - modal ho musi vylozit jako ability.
#[AllowInModal('is-modal-admin')]
class ModalPositionalAbilityContent extends Component
{
    public function render()
    {
        return '<div>admin content</div>';
    }
}

#[AllowInModal]
class ModalUserContent extends Component
{
    public function render()
    {
        return '<div>user content</div>';
    }
}

class ModalWithoutAttribute extends Component
{
    public function render()
    {
        return '<div>no attribute</div>';
    }
}

beforeEach(function () {
    // Livewire sifruje snapshot komponenty, testbench app key nema.
    if (!config('app.key')) {
        config()->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));
    }

    $this->app->register(LivewireServiceProvider::class);
    $this->app->register(BoilerplateServiceProvider::class);

    Livewire::component('modal-guest-content', ModalGuestContent::class);
    Livewire::component('modal-positional-ability-content', ModalPositionalAbilityContent::class);
});

it('rejects invalid openModal arguments', function (array $arguments, string $message) {
    expect(fn () => Livewire::test(Basic::class)->call('openModal', 'modal-guest-content', ...$arguments))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    'size as array'    => [['Title', [], ['lg']], 'Modal size must be one of sm, md, lg, xl, array given (components: "modal-guest-content").'],
    'unknown size'     => [['Title', [], 'huge'], "Modal size must be one of sm, md, lg, xl, 'huge' given"],
    'title as array'   => [[['Edit', 'user']], 'Modal title must be a string, array given'],
    'static as int'    => [['Title', [], 'md', 0], 'Modal static must be a bool, int given'],
    'static as string' => [['Title', [], 'md', 'false'], 'Modal static must be a bool, string given'],
]);

it('does not open the modal when arguments are invalid', function () {
    $component = Livewire::test(Basic::class);

    try {
        $component->call('openModal', 'modal-guest-content', 'Title', [], ['lg']);
    } catch (InvalidArgumentException) {
    }

    $component->assertSet('_livewireComponents', [])->assertSet('size', null);
});

it('turns a null title into an empty string', function () {
    Livewire::test(Basic::class)
        ->call('openModal', 'modal-guest-content', null)
        ->assertSet('title', '');
});

it('keeps valid values untouched', function () {
    Livewire::test(Basic::class)
        ->call('openModal', 'modal-guest-content', 'Original title', [], 'lg', false)
        ->assertSet('title', 'Original title')
        ->assertSet('size', 'lg')
        ->assertSet('static', false)
        ->assertSeeHtml('modal-lg')
        ->assertSee('Original title')
        ->assertSee('guest content');
});

it('accepts named openModal arguments', function () {
    Livewire::test(Basic::class)
        ->dispatch('openModal', livewireComponents: 'modal-guest-content', title: 'Named', size: 'xl')
        ->assertSet('title', 'Named')
        ->assertSeeHtml('modal-xl');
});

it('refuses client updates of locked properties', function (string $property, mixed $value) {
    Livewire::test(Basic::class)->set($property, $value);
})->with([
    'size'   => ['size', ['lg']],
    'static' => ['static', false],
])->throws(CannotUpdateLockedPropertyException::class);

it('accepts a client title update', function () {
    Livewire::test(Basic::class)
        ->call('openModal', 'modal-guest-content', 'Old title')
        ->set('title', 'New title')
        ->assertSet('title', 'New title')
        ->assertSee('New title');
});

it('rejects an array title sent by the client', function () {
    expect(fn () => Livewire::test(Basic::class)
        ->call('openModal', 'modal-guest-content', 'Old title')
        ->set('title', ['New', 'title']))
        ->toThrow(InvalidArgumentException::class, 'Modal title must be a string, array given');
});

it('treats a positional AllowInModal argument as ability', function () {
    Gate::define('is-modal-admin', fn ($user) => $user->name === 'admin');

    Livewire::test(Basic::class)
        ->call('openModal', 'modal-positional-ability-content', 'Admin')
        ->assertSet('_livewireComponents', []);

    Livewire::actingAs((new User())->forceFill(['name' => 'user']))
        ->test(Basic::class)
        ->call('openModal', 'modal-positional-ability-content', 'Admin')
        ->assertSet('_livewireComponents', []);

    Livewire::actingAs((new User())->forceFill(['name' => 'admin']))
        ->test(Basic::class)
        ->call('openModal', 'modal-positional-ability-content', 'Admin')
        ->assertSet('_livewireComponents', 'modal-positional-ability-content')
        ->assertSee('admin content');
});

describe('missing permissions', function () {
    beforeEach(function () {
        Gate::define('is-modal-admin', fn ($user) => $user->name === 'admin');
        Livewire::component('modal-user-content', ModalUserContent::class);
        Livewire::component('modal-without-attribute', ModalWithoutAttribute::class);
    });

    it('closes the modal and shows an error alert when the ability is denied', function () {
        Livewire::actingAs((new User())->forceFill(['name' => 'user']))
            ->test(Basic::class)
            ->call('openModal', 'modal-positional-ability-content', 'Admin')
            ->assertSet('_livewireComponents', [])
            ->assertDispatched('closeModal')
            ->assertNotDispatched('boilerplate-modal-show')
            ->assertDispatched('snackbar', fn ($event, $params) => $params[0]['type'] === 'error'
                && $params[0]['message'] === __('You do not have sufficient permissions for this action.'));
    });

    it('closes the modal and shows an error alert for a guest', function () {
        Livewire::test(Basic::class)
            ->call('openModal', 'modal-user-content', 'Profile')
            ->assertSet('_livewireComponents', [])
            ->assertDispatched('closeModal')
            ->assertDispatched('snackbar');
    });

    it('keeps the open content when another component is denied from inside the modal', function () {
        Gate::define('is-modal-admin', fn ($user) => $user->name === 'admin');

        Livewire::actingAs((new User())->forceFill(['name' => 'user']))
            ->test(Basic::class)
            ->call('openModal', 'modal-user-content', 'Profile')
            ->call('openModal', 'modal-positional-ability-content', 'Admin')
            ->assertSet('_livewireComponents', 'modal-user-content')
            ->assertNotDispatched('closeModal')
            ->assertDispatched('snackbar');
    });

    it('closes the modal and reports a component that cannot be opened in it, without a permission alert', function () {
        Exceptions::fake();

        Livewire::actingAs((new User())->forceFill(['name' => 'admin']))
            ->test(Basic::class)
            ->call('openModal', 'modal-without-attribute', 'Broken')
            ->assertSet('_livewireComponents', [])
            ->assertDispatched('closeModal')
            ->assertNotDispatched('snackbar');

        Exceptions::assertReported(fn (InvalidArgumentException $e) => str_contains($e->getMessage(), 'modal-without-attribute'));
    });

    it('checks the gate only once per request', function () {
        $checks = 0;
        Gate::define('is-modal-admin', function ($user) use (&$checks) {
            $checks++;

            return $user->name === 'admin';
        });

        // openModal() and render() both check the component in the same request.
        Livewire::actingAs((new User())->forceFill(['name' => 'admin']))
            ->test(Basic::class)
            ->call('openModal', 'modal-positional-ability-content', 'Admin')
            ->assertSee('admin content');

        expect($checks)->toBe(1);
    });

    it('shows the content without an alert when the component opens', function () {
        Livewire::actingAs((new User())->forceFill(['name' => 'admin']))
            ->test(Basic::class)
            ->call('openModal', 'modal-positional-ability-content', 'Admin')
            ->assertDispatched('boilerplate-modal-show')
            ->assertNotDispatched('closeModal')
            ->assertNotDispatched('snackbar');
    });
});
