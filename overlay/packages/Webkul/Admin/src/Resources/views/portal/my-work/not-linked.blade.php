{{-- My work for a login that is not linked to a worker (MyWorkController). --}}
<x-admin::layouts>
    <x-slot:title>
        My work
    </x-slot>

    @include('admin::portal.my-work.partials.styles')

    <div class="mw" v-pre>
        <div class="mw-panel mw-empty" role="status">
            <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="margin: 0 auto 10px;"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>
            <strong>Your login isn't linked to a worker yet</strong>
            Ask the office to link it: Contacts &gt; Workers &gt; your name &gt; Login account.
            Then your visits, route and customer details show up here.
        </div>
    </div>
</x-admin::layouts>
