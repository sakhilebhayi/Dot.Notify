{{-- EA-5 (U-04): one on/off control for channels, rules and templates, the same switch Connected apps uses. Someone who
     may change it gets the switch (role=switch, its state read out, "On"/"Off" beside it); anyone else sees the state. --}}
@props(['on', 'label', 'action', 'can' => false])
@if($can)
    <span class="ca-switchline">
        <button type="button" role="switch" class="ca-switch" aria-checked="{{ $on ? 'true' : 'false' }}" aria-label="{{ $label }}"
            wire:click="{{ $action }}" wire:loading.attr="disabled" wire:target="{{ $action }}"></button>
        <span aria-hidden="true">{{ $on ? 'On' : 'Off' }}</span>
    </span>
@else
    <x-status :kind="$on ? 'on' : 'off'" :label="$on ? 'Active' : 'Inactive'" />
@endif
