@include('errors.simple', [
    'code'  => '429',
    'title' => __('Too many requests'),
    'text'  => __('You asked for many pages in a short time. Wait a minute and try again.'),
])
