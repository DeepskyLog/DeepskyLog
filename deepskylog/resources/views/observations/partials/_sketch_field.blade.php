{{-- The drawing of an observation, with a preview --}}
<div class="mt-3">
    <label class="block text-xs text-gray-400 mb-1">{{ __('Sketch / Drawing') }}</label>
    <div class="mb-2">@include('observations.partials._drawings_only')</div>
    <div class="flex items-start gap-4">
        <div>
            <input id="sketch_input" type="file" name="sketch" accept="image/*" class="block w-full text-sm text-gray-400 file:rounded file:px-3 file:py-2 file:bg-gray-700 file:text-white" />
        </div>
        <div>
            <img id="sketch_preview" src="" alt="{{ __('Sketch preview') }}" class="hidden w-48 rounded border border-gray-700" />
        </div>
    </div>
    <script>
        (function(){
            const input = document.getElementById('sketch_input');
            const preview = document.getElementById('sketch_preview');
            if (!input) return;
            input.addEventListener('change', function(e){
                const f = this.files && this.files[0];
                if (!f) { preview.src = ''; preview.classList.add('hidden'); return; }
                try {
                    const url = URL.createObjectURL(f);
                    preview.src = url;
                    preview.classList.remove('hidden');
                } catch (err) {
                    // ignore preview errors
                }
            });
        })();
    </script>
</div>
