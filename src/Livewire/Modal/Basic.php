<?php

namespace SteelAnts\LaravelBoilerplate\Livewire\Modal;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Exceptions\ComponentNotFoundException;
use Livewire\Mechanisms\ComponentRegistry;
use ReflectionClass;
use SteelAnts\LaravelBoilerplate\Attributes\AllowInModal;

class Basic extends Component
{
    private const SIZES = ['sm', 'md', 'lg', 'xl'];

    protected $listeners = [
        'openModal',
        'closeModal',
    ];

    #[Locked]
    public $_livewireComponents = [];

    #[Locked]
    public $_livewireComponentParameters = [];

    public $model = null;

    public $parameters = [];

    public $modalId;

    /*
     * Zamerne bez PHP typu: Livewire TypeError pri updatu meni na abort(419) bez reportu chyby.
     * Neplatne hodnoty proto vyhazuji InvalidArgumentException, ktera se reportuje normalne.
     *
     * title neni Locked: event set-modal-title ho meni jen v prohlizeci ($wire.title, bez requestu
     * navic) a na server dorazi s dalsim requestem. Jde o zobrazovany text, Blade ho escapuje,
     * a updatedTitle() kontroluje typ.
     */

    /** @var string */
    public $title;

    /** @var string */
    #[Locked]
    public $size;

    /** @var bool */
    #[Locked]
    public $static;

    /**
     * Open modal
     *
     * Parametry nemaji PHP typy schvalne - TypeError by Livewire v produkci prevedl na 419 Page
     * expired a chyba by se nereportovala. Kontrola je proto rucni a vyhazuje InvalidArgumentException.
     *
     * @param string|array $livewireComponents Component name, can be array
     * @param string|null $title Modal title
     * @param array $parameters Component parameters
     * @param 'sm'|'md'|'lg'|'xl' $size Modal size
     * @param bool $static Static backdrop, modal does not close on click outside or Esc
     * @return void
     * @throws InvalidArgumentException
     */
    public function openModal($livewireComponents, $title = "", $parameters = [], $size = 'md', $static = true)
    {
        if ($title !== null && !is_string($title)) {
            throw new InvalidArgumentException(sprintf('Modal title must be a string, %s given (components: %s).', get_debug_type($title), json_encode($livewireComponents)));
        }

        if (!in_array($size, self::SIZES, true)) {
            throw new InvalidArgumentException(sprintf('Modal size must be one of %s, %s given (components: %s).', implode(', ', self::SIZES), is_string($size) ? "'{$size}'" : get_debug_type($size), json_encode($livewireComponents)));
        }

        if (!is_bool($static)) {
            throw new InvalidArgumentException(sprintf('Modal static must be a bool, %s given (components: %s).', get_debug_type($static), json_encode($livewireComponents)));
        }

        foreach ((array) $livewireComponents as $component) {
            $access = $this->componentAccess($component);

            if ($access === true) {
                continue;
            }

            if ($access === false) {
                alert()->error(__('You do not have sufficient permissions for this action.'))->now();
            } else {
                // A bug in the application, not a permission problem: log it instead of telling the user.
                report(new InvalidArgumentException(sprintf('Component %s cannot be opened in a modal: it does not exist or has no #[AllowInModal].', json_encode($component))));
            }

            // The browser has opened the modal with a spinner. Close it, unless it already shows
            // other content (opened again from inside the modal), which then stays.
            if (empty($this->_livewireComponents)) {
                $this->dispatch('closeModal');
            }

            return;
        }

        $this->_livewireComponents = $livewireComponents;
        $this->_livewireComponentParameters = $parameters;
        $this->title = $title ?? '';
        $this->size = $size;
        $this->static = $static;

        // Hides the spinner the browser shows from opening until this answer.
        $this->dispatch('boilerplate-modal-show');
    }

    public function updatedTitle()
    {
        if ($this->title !== null && !is_string($this->title)) {
            throw new InvalidArgumentException(sprintf('Modal title must be a string, %s given (components: %s).', get_debug_type($this->title), json_encode($this->_livewireComponents)));
        }
    }

    public function closeModal()
    {
        $this->reset('_livewireComponents');
        $this->reset('_livewireComponentParameters');
        $this->reset('title');
    }

    public function mount()
    {
        $this->modalId = ('modal-' . Str::random(5));
    }

    public function render()
    {
        foreach ((array) $this->_livewireComponents as $component) {
            if ($this->componentAccess($component) !== true) {
                $this->dispatch('closeModal');

                return view('boilerplate::livewire.modal.basic', [
                    'livewireComponents'          => [],
                    'livewireComponentParameters' => [],
                ]);
            }
        }

        return view('boilerplate::livewire.modal.basic', [
            'livewireComponents'          => $this->_livewireComponents,
            'livewireComponentParameters' => $this->_livewireComponentParameters,
        ]);
    }

    /**
     * True when allowed, false when the user lacks the permission, null when the component
     * cannot be opened in a modal at all (unknown, or without #[AllowInModal]) - that is a bug,
     * not a permission problem, so the user gets no permission alert for it.
     *
     * openModal() and render() run in the same request, once() checks the gate only once per
     * component and request.
     */
    private function componentAccess(string $alias): ?bool
    {
        return once(function () use ($alias): ?bool {
            try {
                // Livewire 3 has the ComponentRegistry, Livewire 4 resolves components through its factory
                $class = class_exists(ComponentRegistry::class)
                    ? app(ComponentRegistry::class)->getClass($alias)
                    : app('livewire.factory')->resolveComponentClass($alias);
            } catch (ComponentNotFoundException) {
                return null;
            }

            if (!$class) {
                return null;
            }

            $attribute = $this->resolveAllowInModal($class);

            if (!$attribute) {
                return null;
            }

            if ($attribute->ability) {
                return Gate::allows($attribute->ability, $attribute->arguments);
            }

            return $attribute->asGuest || auth()->check();
        });
    }

    private function resolveAllowInModal(string $class): ?AllowInModal
    {
        $attribute = (new ReflectionClass($class))->getAttributes(AllowInModal::class)[0] ?? null;

        if (!$attribute) {
            return null;
        }

        return new AllowInModal(...$this->normalizeArguments($attribute->getArguments()));
    }

    /**
     * Driv se v projektech psalo #[AllowInModal('is-system-admin')]. Retezec tim ale padal
     * do prvniho parametru bool $asGuest, PHP ho zkoalescovalo na true a kontrola opravneni
     * se nikdy neprovedla. Takovy zapis se proto prepise na pojmenovany argument ability.
     */
    private function normalizeArguments(array $arguments): array
    {
        if (isset($arguments[0]) && is_string($arguments[0]) && !isset($arguments['ability'])) {
            $arguments['ability'] = $arguments[0];
            unset($arguments[0]);
        }

        return $arguments;
    }
}
