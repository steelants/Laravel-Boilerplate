<div>
    <div aria-hidden="true" aria-labelledby="{{ $modalId }}-label" class="modal fade" id="{{ $modalId }}" tabindex="-1" wire:ignore.self>
        <div class="modal-dialog modal-{{ $size }} modal-fullscreen-sm-down">
            <div class="modal-content">
                <div class="modal-header">
                    @yield('modal-header')
                    <h5 class="modal-title" id="{{ $modalId }}-label">{{ $title }}</h5>
                    <button aria-label="Close" class="btn-close" data-bs-dismiss="modal" type="button"></button>
                </div>
                <div class="modal-body">
                    {{-- Shown from opening until the server answers, wire:ignore keeps it out of the morph. --}}
                    <div class="modal-loading text-center py-4 d-none" wire:ignore>
                        <div class="spinner-border text-secondary" role="status">
                            <span class="visually-hidden">{{ __('Loading...') }}</span>
                        </div>
                    </div>
                    @if (isset($livewireComponents))
                        @foreach ((array) $livewireComponents as $livewireComponentName)
                            @livewire($livewireComponentName, $livewireComponentParameters, key($livewireComponentName))
                        @endforeach
                    @endif
                </div>
            </div>
        </div>
    </div>
    @script
        <script>
            const myModalEl = document.getElementById('{{ $modalId }}');
            const loadingEl = myModalEl.querySelector('.modal-loading');
            // True between show() and shown.bs.modal: Bootstrap ignores hide() during the show animation.
            let opening = false;
            // The spinner shows only when the server takes longer than this, a quick answer does not flash it.
            const loadingDelay = 200;
            let loadingTimer = null;

            const hideLoading = () => {
                clearTimeout(loadingTimer);
                loadingEl.classList.add('d-none');
            };

            const hideModal = () => {
                hideLoading();
                if (opening) {
                    myModalEl.addEventListener('shown.bs.modal', () => bootstrap.Modal.getInstance(myModalEl)?.hide(), {once: true});
                    return;
                }
                bootstrap.Modal.getInstance(myModalEl)?.hide();
            };

            myModalEl.addEventListener('shown.bs.modal', () => opening = false);

            // The modal opens at once with a spinner, the server then checks the permissions
            // (Basic::openModal) and sends either the content or closeModal with an alert.
            Livewire.on('openModal', event => {
                // Parametr static prijde bud pojmenovane, nebo jako 5. pozicni argument.
                const staticValue = event.static ?? event[4] ?? null;
                const staticBool = (staticValue == null)
                    ? true
                    : (typeof staticValue === 'boolean')
                        ? staticValue
                        : Boolean(staticValue);
                // Opened again from inside the modal: the open content stays until the new one comes.
                if (myModalEl.classList.contains('show')) {
                    return;
                }
                clearTimeout(loadingTimer);
                loadingTimer = setTimeout(() => loadingEl.classList.remove('d-none'), loadingDelay);
                opening = true;
                // getOrCreateInstance() keeps the options of the first opening, a new instance
                // applies static of this one.
                bootstrap.Modal.getInstance(myModalEl)?.dispose();
                new bootstrap.Modal(myModalEl, {'backdrop': staticBool ? 'static' : true, 'keyboard': !staticBool}).show();
            })
            // Sent by the server once the content may be shown.
            $wire.on('boilerplate-modal-show', () => {
                hideLoading();
            })
            Livewire.on('closeModal', () => {
                hideModal();
            })
            Livewire.on('set-modal-title', event => {
                // Jen v prohlizeci, na server se titulek dostane s dalsim requestem (bez requestu navic).
                const title = event.title ?? event[0] ?? '';
                $wire.title = title;
                document.getElementById('{{ $modalId }}-label').textContent = title;
            })
            window.addEventListener('close-modal', function() {
                hideModal();
            })
            myModalEl.addEventListener('hidden.bs.modal', event => {
                Livewire.dispatch('closeModal', {'type' : 'close'});
            })
        </script>
    @endscript
</div>
