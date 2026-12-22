@include(request()->hasSession() ? 'errors.page' : 'errors.simple', [
    'code'  => '401',
    'title' => __('You have to log in'),
    'text'  => __('This page is only for observers who are logged in.'),
    'login' => true,
])
