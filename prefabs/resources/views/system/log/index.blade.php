<x-dynamic-component :component="$layout">
    <div class="container-xl">
        <div class="page-header">
            <h1 class="hide-mobile">{{ __('Logs')}}</h1>
            <div class="d-flex align-items-center gap-2">
                @if (config('boilerplate.features.log_share.enabled') && Route::has('system.log.share'))
                    <button type="button" class="btn btn-secondary" id="log-share-button" data-url="{{ route('system.log.share') }}">
                        <i class="fa-solid fa-share-nodes me-2"></i><span>{{ __('Share link (:minutes min)', ['minutes' => config('boilerplate.features.log_share.minutes')]) }}</span>
                    </button>
                @endif
                <x-boilerplate::form-button :action="route('system.log.clear')" :confirm="__('Do you really want to clear all logs?')" :label="__('Clear logs')" />
            </div>
        </div>

        <div class="input-group mb-4 d-none" id="log-share-result">
            <input type="text" class="form-control" id="log-share-url" readonly>
            <button type="button" class="btn btn-outline-secondary" id="log-share-copy">{{ __('Copy') }}</button>
        </div>

        <div class="row g-3 mb-4">
            @foreach ($todayStats as $stat => $value)
                <div class="col-md-3">
                    <div class="card">
                        <div class="card-body ">
                            <div class="h5 fw-medium">{{ $stat }}</div>
                            <div class="h1 mb-0 {{$stat == "ERROR" ? "text-danger" : "" }}{{$stat == "WARNING" ? "text-warning" : "" }}">{{ $value ?? '??' }}</div>
                            <small class="text-body-tertiary">{{ __('today') }}</small>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th scope="col">{{ __('Name')}}</th>
                        <th scope="col">{{ __('Size')}}</th>
                        <th scope="col" class="text-end">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($items as $item)
                        <tr>
                            <th scope="row">
                                <a href="{{ route('system.log.detail', ['file' => $item['fileName']]) }}#end">{{ $item['fileName'] }}</a>
                            </th>
                            <td>
                                {{ $item['humanReadableSize'] }}
                            </td>
                            <td class="text-end">
                                <a href='{{ route('system.log.download', ['file' => $item['fileName']]) }}' class="btn btn-primary">
                                    <i class="fa-solid fa-download"></i>
                                </a>
                                <x-boilerplate::form-button :action="route('system.log.delete', ['file' => $item['fileName']])" :confirm="__('Are you sure?')" :title="__('Remove')" />
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    @push('scripts')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const button = document.getElementById('log-share-button');
            if (!button) {
                return;
            }

            const input = document.getElementById('log-share-url');

            button.addEventListener('click', async function () {
                const response = await fetch(button.dataset.url, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    },
                });

                if (!response.ok) {
                    alert(@js(__('Link could not be created.')));
                    return;
                }

                input.value = (await response.json()).url;
                document.getElementById('log-share-result').classList.remove('d-none');
                input.select();
            });

            document.getElementById('log-share-copy').addEventListener('click', function () {
                navigator.clipboard.writeText(input.value);
            });
        });
    </script>
    @endpush
</x-dynamic-component>
