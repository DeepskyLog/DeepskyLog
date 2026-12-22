@include(request()->hasSession() ? 'errors.page' : 'errors.simple', [
    'code'  => '403',
    'title' => __('No access'),
    'text'  => __('You may not open this page with your account, or in the role you work in now.'),
    'login' => true,
])
