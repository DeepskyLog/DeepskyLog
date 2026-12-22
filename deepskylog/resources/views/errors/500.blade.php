@include('errors.simple', [
    'code'  => '500',
    'title' => __('Something went wrong'),
    'text'  => __('There was an error on our side. Try again in a while; if it keeps happening, tell the DeepskyLog team what you were doing.'),
])
