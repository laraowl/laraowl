@include('mail::notification', [
    'heading' => __('LaraOwl Alert'),
    'introLines' => [$messageContent],
    'actionText' => __('Go to Dashboard'),
    'actionUrl' => config('app.url'),
])
