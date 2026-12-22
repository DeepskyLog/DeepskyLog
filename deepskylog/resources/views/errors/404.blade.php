@include(request()->hasSession() ? 'errors.page' : 'errors.simple', [
    'code'  => '404',
    'title' => __('Page not found'),
    'text'  => __('We searched the whole field, but there is nothing at this position. The page may have been moved or deleted, or the address is not right.'),
    'search' => true,
])
