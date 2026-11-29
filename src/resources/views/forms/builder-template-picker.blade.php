<div class="mforms-builder-template-picker" data-form-template-picker x-show="choosingTemplate">
    <h3 class="mforms-builder-template-picker-title">Start with a template</h3>
    <p class="description">
        @if($requiresTemplate)
            Choose a template to start building this form.
        @else
            Choose a template to start building this form, or start from scratch.
        @endif
    </p>
    <label class="screen-reader-text" for="mforms-template-select">Template</label>
    <select id="mforms-template-select" data-form-template-select>
        @foreach($templateOptions as $key => $title)
            <option value="{{ $key }}">{{ $title }}</option>
        @endforeach
    </select>
    <div class="mforms-builder-template-picker-actions">
        <button
            type="button"
            class="button button-primary"
            @click.prevent="startWithTemplate($el.closest('.meros-form-builder'), $el.closest('[data-form-template-picker]').querySelector('[data-form-template-select]').value)"
        >Use template</button>
        @unless($requiresTemplate)
            <button
                type="button"
                class="button"
                @click.prevent="startFromScratch($el.closest('.meros-form-builder'))"
            >Start from scratch</button>
        @endunless
    </div>
</div>
