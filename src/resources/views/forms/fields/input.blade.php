@php($isPassword = ($attributes['type'] ?? null) === 'password')

@if($isPassword)
<div class="nice-form-group meros-password-control" x-data="{ visible: false }">
@endif
<input
    id="{{ $id }}"
    name="{{ $name }}"
    title="{{ $label }}"
    {!! $attributeString !!}
    class="{!! $classString !!}"
    value="{{ $defaultValue }}"
    @if($isPassword) :type="visible ? 'text' : 'password'" @endif
/>
@if($isPassword)
    <button
        type="button"
        class="meros-password-toggle"
        aria-label="Show password"
        :aria-pressed="visible ? 'true' : 'false'"
        :title="visible ? 'Hide password' : 'Show password'"
        @click="visible = !visible"
        x-cloak
    >
        <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
            <path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z" />
            <circle cx="12" cy="12" r="3" />
            <line x1="4" y1="20" x2="20" y2="4" x-show="visible" />
        </svg>
    </button>
</div>
@endif