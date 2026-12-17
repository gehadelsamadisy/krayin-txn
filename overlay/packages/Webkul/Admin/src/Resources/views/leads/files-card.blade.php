{{-- "Files" card on a lead page (view hook in AppServiceProvider): every file of the lead, any type: added here
     by the office, or by a worker on one of the lead's visits (My work). Support\Portal\LeadFiles,
     Lead\LeadFilesController. Data: $lead (from the hook). --}}
@if (isset($lead) && $lead && bouncer()->hasPermission('leads.view'))
    @php
        $files = \Webkul\Admin\Support\Portal\LeadFiles::forLead($lead->id);
        $canEdit = bouncer()->hasPermission('leads.edit');
        $left = \Webkul\Admin\Support\Portal\LeadFiles::left($lead->id);
        $maxMb = \Webkul\Admin\Support\Portal\LeadFiles::maxMb();
        $timezone = config('slot_finder.timezone');
        $visitDates = \Illuminate\Support\Facades\DB::table('activities')->whereIn('id', $files->pluck('activity_id')->filter()->unique())->pluck('schedule_from', 'id');
    @endphp

    @include('admin::settings.txn.partials.tc-styles')

    <section v-pre class="tc tc-card is-plain" id="files" style="margin-top: 12px;">
        @include('admin::settings.txn.partials.card-head', [
            'icon' => 'upload',
            'title' => 'Files',
            'text' => $files->isEmpty() ? 'Photos, PDFs, documents: any file. Workers\' photos from the visits show here too.' : $files->count().' '.($files->count() === 1 ? 'file' : 'files').', from the office and the workers.',
        ])
        <div class="tc-body" style="gap: 12px;">
            @if ($errors->has('files') || $errors->has('files.*'))
                <div class="tc-alert" role="alert">{{ $errors->first('files') ?: $errors->first('files.*') }}</div>
            @endif

            @if ($files->isNotEmpty())
                <ul class="lf-list">
                    @foreach ($files as $file)
                        @php
                            $url = route('admin.leads.files.show', $file->id);
                            $name = \Webkul\Admin\Support\Portal\LeadFiles::name($file);
                            $visitAt = $file->activity_id && ! empty($visitDates[$file->activity_id]) ? \Carbon\Carbon::parse($visitDates[$file->activity_id])->format('M j') : null;
                        @endphp
                        <li class="lf-row">
                            <a href="{{ $url }}" target="_blank" rel="noopener" class="lf-thumb" aria-hidden="true" tabindex="-1">
                                @if (\Webkul\Admin\Support\Portal\LeadFiles::isImage($file))
                                    <img src="{{ $url }}" alt="" loading="lazy">
                                @else
                                    <span>{{ mb_substr(\Webkul\Admin\Support\Portal\LeadFiles::kind($file), 0, 4) }}</span>
                                @endif
                            </a>
                            <div class="lf-info">
                                <a href="{{ $url }}" target="_blank" rel="noopener" class="lf-name">{{ $name }}</a>
                                <small>
                                    {{ $file->uploaded_by }}{{ $file->worker_id ? ' (worker)' : '' }},
                                    {{ \Carbon\Carbon::parse($file->created_at)->setTimezone($timezone)->format('M j, g:i A') }}
                                    · {{ \Webkul\Admin\Support\Portal\LeadFiles::size($file) }}
                                    @if ($file->activity_id && bouncer()->hasPermission('appointments'))
                                        · <a href="{{ route('admin.appointments.show', $file->activity_id) }}">visit{{ $visitAt ? ' '.$visitAt : '' }}</a>
                                    @elseif ($file->activity_id)
                                        · visit{{ $visitAt ? ' '.$visitAt : '' }}
                                    @endif
                                </small>
                            </div>
                            @if ($canEdit)
                                <form method="POST" action="{{ route('admin.leads.files.delete', $file->id) }}" onsubmit="return confirm({{ json_encode('Delete '.$name.'? This cannot be undone.') }})">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="tc-btn is-danger">Delete</button>
                                </form>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($canEdit)
                @if ($left > 0)
                    <form method="POST" action="{{ route('admin.leads.files.store', $lead->id) }}" enctype="multipart/form-data" class="lf-upload" data-max-mb="{{ $maxMb }}" data-left="{{ $left }}">
                        @csrf
                        <label class="tc-btn">
                            @include('admin::settings.txn.partials.icon', ['name' => 'upload', 'size' => 14])
                            Add files
                            <input type="file" name="files[]" multiple class="lf-input"
                                onchange="const f = this.form, max = +f.dataset.maxMb * 1048576, big = [...this.files].filter(x => x.size > max); if (! this.files.length) return; if (this.files.length > +f.dataset.left) { alert('You can add ' + f.dataset.left + ' more file(s) to this lead.'); this.value = ''; return; } if (big.length) { alert(big.map(x => x.name).join(', ') + ': larger than ' + f.dataset.maxMb + ' MB.'); this.value = ''; return; } f.querySelector('[data-busy]').hidden = false; f.submit();">
                        </label>
                        <span class="lf-note" data-busy hidden>Uploading…</span>
                        <span class="lf-note">Any file type, up to {{ $maxMb }} MB each, {{ $left }} more on this lead. The workers on this lead's visits can see them.</span>
                    </form>
                @else
                    <p class="lf-note">This lead has the most files allowed. Delete one to add more.</p>
                @endif
            @endif
        </div>
    </section>

    @pushOnce('styles')
        <style>
            .tc .lf-list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 6px; }
            .tc .lf-row { display: grid; grid-template-columns: 44px minmax(0, 1fr) auto; align-items: center; gap: 10px; padding: 6px 8px; border: 1px solid var(--tc-line); border-radius: 8px; }
            .tc .lf-thumb { width: 44px; height: 44px; border-radius: 6px; overflow: hidden; display: grid; place-items: center; background: var(--tc-band); border: 1px solid var(--tc-line); text-decoration: none; }
            .tc .lf-thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
            .tc .lf-thumb span { font-size: 10.5px; font-weight: 700; color: var(--tc-muted); letter-spacing: .03em; }
            .tc .lf-info { display: flex; flex-direction: column; gap: 2px; min-width: 0; }
            .tc .lf-name { font-size: 13px; font-weight: 600; color: var(--tc-ink); text-decoration: none; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .tc .lf-name:hover { color: var(--tc-brand); text-decoration: underline; }
            .tc .lf-info small { font-size: 12px; color: var(--tc-muted); }
            .tc .lf-info small a { color: var(--tc-brand); }
            .tc .lf-upload { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
            .tc .lf-upload label { position: relative; overflow: hidden; }
            .tc .lf-input { position: absolute; inset: 0; opacity: 0; cursor: pointer; }
            .tc .lf-note { font-size: 12px; color: var(--tc-muted); margin: 0; }
        </style>
    @endPushOnce
@endif
