{{-- Zweck und Geschäftsnummer für alle Abfragen des Protokolls (#436); Eingabe $back: Seite nach dem Speichern --}}
@if ($purpose !== null)
    <p>{{ __('eduksx::access.audit_purpose_now', ['purpose' => __('eduksx::access.audit_purpose_'.$purpose->category), 'case' => $purpose->case]) }}</p>
@endif
<form method="post" action="{{ route('eduksx.access.audit.purpose') }}">
    @csrf
    <input type="hidden" name="zurueck" value="{{ $back }}">
    <fieldset>
        <legend>{{ __('eduksx::access.'.($purpose === null ? 'audit_purpose' : 'audit_purpose_change')) }}</legend>
        <p>{{ __('eduksx::access.audit_purpose_intro') }}</p>
        <p>
            <label for="zweck">{{ __('eduksx::access.audit_purpose_category') }}</label>
            <select id="zweck" name="zweck" required>
                <option value="">{{ __('eduksx::access.audit_purpose_choose') }}</option>
                @foreach (\EduKSX\Core\Security\AuditPurpose::CATEGORIES as $value)
                    <option value="{{ $value }}" @selected($purpose?->category === $value)>{{ __('eduksx::access.audit_purpose_'.$value) }}</option>
                @endforeach
            </select>
        </p>
        <p>
            <label for="geschaeftsnummer">{{ __('eduksx::access.hold_case') }}</label>
            <input type="text" id="geschaeftsnummer" name="geschaeftsnummer" value="{{ $purpose?->case }}" required maxlength="50" autocomplete="off" aria-describedby="geschaeftsnummer-hinweis">
            <span id="geschaeftsnummer-hinweis">{{ __('eduksx::access.audit_purpose_case_hint') }}</span>
        </p>
        <button type="submit">{{ __('eduksx::access.audit_purpose_save') }}</button>
    </fieldset>
</form>
