<section class="chrono-admin-pane" data-admin-pane="rules" @if($adminSection !== 'rules') hidden @endif>
    <div id="pause-settings" class="card mb-4">
        <div class="card-header"><h2 class="card-title">Pausenregeln</h2></div>
        <div class="card-body">
            <form method="post" class="space-y-4">
                @csrf
                <input type="hidden" name="update_pause_settings" value="1">
                <fieldset @disabled(! $adminPauseSettings->enabled) class="space-y-4">
                <div class="table-responsive"><table class="table table-vcenter mb-3" id="pauseSettingsTable">
                    <thead><tr>
                        <th class="text-left">Arbeitszeit ab (Std.)</th>
                        <th class="text-left">Mindestpause (Min.)</th>
                        <th class="text-left">{{ $page->copy->text('TABLE_HEADER_ACTIONS') }}</th>
                    </tr></thead>
                    <tbody>
                    @foreach ($adminPauseSettings->rules as $setting)
                        @include('chrono.admin.pause-rule', ['rule' => $setting])
                    @endforeach
                    </tbody>
                </table></div>
                <template id="pause-rule-template">
                    @include('chrono.admin.pause-rule', ['rule' => []])
                </template>
                <div class="d-flex flex-wrap align-items-center gap-2">
                <button type="button" id="addRow" class="btn btn-outline-secondary"><i class="fas fa-plus mr-2" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 4v16M4 12h16"/></svg></i>Regel ergänzen</button>
                <button type="submit" class="btn btn-primary ms-auto"><i class="fas fa-save mr-2" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M5 3h12l4 4v14H3V3zM7 3v6h10V3M7 21v-8h10v8"/></svg></i>Speichern</button>
                </div>
                </fieldset>
            </form>
        </div>
    </div>

</section>
