@php($coordinatorBand = app(\App\Services\CoordinatorReminderBandService::class)->forSales(auth()->user()))
@if($coordinatorBand)
    <section class="coordinator-band" role="status" aria-label="Pengingat koordinator"
             x-data="{
                visible: true,
                key: 'coordinator-band:' + @js($coordinatorBand['dismiss_key']),
                init() {
                    try {
                        const until = Number(window.localStorage.getItem(this.key) || 0);
                        this.visible = ! until || until < Date.now();
                    } catch (error) {
                        this.visible = true;
                    }
                },
                dismiss() {
                    this.visible = false;
                    try {
                        window.localStorage.setItem(this.key, String(Date.now() + 3600000));
                    } catch (error) {}
                }
             }"
             x-show="visible" x-cloak>
        <strong>{{ $coordinatorBand['title'] }}</strong>
        <p>{{ $coordinatorBand['message'] }}</p>
        <div class="coordinator-band-actions">
            <a class="coordinator-band-action" href="{{ $coordinatorBand['action_url'] }}">{{ $coordinatorBand['action_label'] }}</a>
            <button type="button" class="coordinator-band-later" @click="dismiss()">Nanti</button>
        </div>
    </section>
@endif
