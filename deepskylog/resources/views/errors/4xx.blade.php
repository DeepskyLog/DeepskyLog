{{-- The other errors of this kind --}}
@include('errors.simple', [
    'code'  => $exception->getStatusCode(),
    'title' => __('This request is not possible'),
    'text'  => __('DeepskyLog cannot do anything with this request. Go back and try it another way.'),
])
