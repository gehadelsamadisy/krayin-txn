{{-- Lead page (view hook in AppServiceProvider): a note when a reply of this lead's customer waits on Human Review Needed. Data: $lead. --}}
@if (isset($lead) && bouncer()->hasPermission('ai_reviews') && \Webkul\Admin\Support\Ai\ReplyBookingEngine::ready())
    @php
        $pending = \Illuminate\Support\Facades\DB::table('txn_ai_reviews')->where('lead_id', $lead->id)->where('status', 'pending')->orderByDesc('id')->get(['reason', 'kind']);
    @endphp

    @if ($pending->isNotEmpty())
        @include('admin::settings.txn.partials.tc-styles')

        <section v-pre class="tc tc-card is-plain" style="margin-top: 12px;">
            @include('admin::settings.txn.partials.card-head', [
                'icon' => 'sparkle',
                'title' => $pending->count().' human review'.($pending->count() === 1 ? '' : 's').' needed',
                'text' => $pending->first()->reason,
                'aside' => '<a href="'.e(route('admin.leads.ai_reviews')).'" class="tc-btn">Open Human Review Needed</a>',
            ])
        </section>
    @endif
@endif
