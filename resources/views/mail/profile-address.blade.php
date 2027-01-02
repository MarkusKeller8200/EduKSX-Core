<x-mail::message>
# {{ __('eduksx::auth.federation_profile_mail_subject') }}

{{ __('eduksx::auth.federation_profile_mail_text', ['app' => config('app.name')]) }}

{{ __('eduksx::auth.federation_profile_mail_objection') }} {{ $objection }}
</x-mail::message>
