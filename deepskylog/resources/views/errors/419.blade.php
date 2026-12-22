@include(request()->hasSession() ? 'errors.page' : 'errors.simple', [
    'code'  => '419',
    'title' => __('This page has expired'),
    'text'  => __('The page was open for too long, so what you sent has not been saved. Open the form again and send it once more.'),
    'reload' => true,
])
