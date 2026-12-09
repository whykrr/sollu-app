<x-pulse>
    <div class="col-span-full flex items-center justify-end">
        <form method="POST" action="{{ route('pulse.logout') }}">
            @csrf
            <button type="submit"
                class="px-3 py-1.5 text-xs font-medium rounded-md border border-gray-300 dark:border-gray-700 text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-800">
                Keluar Pulse
            </button>
        </form>
    </div>

    @if (config('pulse.cards.servers', true))
        <livewire:pulse.servers cols="full" />
    @endif

    @if (config('pulse.cards.usage', true))
        <livewire:pulse.usage cols="4" rows="2" />
    @endif

    @if (config('pulse.cards.queues', true))
        <livewire:pulse.queues cols="4" />
    @endif

    @if (config('pulse.cards.cache', true))
        <livewire:pulse.cache cols="4" />
    @endif

    @if (config('pulse.cards.slow_queries', true))
        <livewire:pulse.slow-queries cols="full" />
    @endif

    @if (config('pulse.cards.reverb_connections', true))
        <livewire:reverb.connections lazy cols="full" />
    @endif

    @if (config('pulse.cards.reverb_messages', true))
        <livewire:reverb.messages lazy cols="full" />
    @endif

    @if (config('pulse.cards.exceptions', true))
        <livewire:pulse.exceptions cols="full" />
    @endif

    @if (config('pulse.cards.slow_requests', true))
        <livewire:pulse.slow-requests cols="6" />
    @endif

    @if (config('pulse.cards.slow_jobs', true))
        <livewire:pulse.slow-jobs cols="6" />
    @endif

    @if (config('pulse.cards.slow_outgoing_requests', true))
        <livewire:pulse.slow-outgoing-requests cols="6" />
    @endif
</x-pulse>
