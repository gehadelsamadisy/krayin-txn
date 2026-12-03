{{-- Bulk email (text part), Support\BulkEmail\BulkSender::render(). --}}
{!! $bodyText !!}
@if ($buttonUrl)

{!! $buttonLabel !!}: {!! $buttonUrl !!}
@endif

--
{!! $footerText !!}
@if ($postalAddress)

{!! $postalAddress !!}
@endif
