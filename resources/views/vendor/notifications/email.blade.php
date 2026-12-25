{{-- Laravel resolves mail:: to the HTML or plain-text directory for each MIME part. --}}
@include('mail::notification', ['heading' => $greeting ?: ($subject ?: __('Notification'))])
