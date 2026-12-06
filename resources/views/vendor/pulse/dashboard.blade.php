<x-pulse>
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
        <livewire:pulse.slow-queries cols="8" />
    @endif

    @if (config('pulse.cards.reverb_connections', true))
        <livewire:reverb.connections lazy cols="full" />
    @endif

    @if (config('pulse.cards.reverb_messages', true))
        <livewire:reverb.messages lazy cols="full" />
    @endif

    @if (config('pulse.cards.exceptions', true))
        <livewire:pulse.exceptions cols="6" />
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
