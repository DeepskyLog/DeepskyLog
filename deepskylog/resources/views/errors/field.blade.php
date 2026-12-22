{{-- An empty eyepiece field: a few stars, and a dashed circle where the object should be --}}
<svg viewBox="0 0 200 200" width="100%" height="100%" aria-hidden="true">
    <circle cx="100" cy="100" r="96" fill="#030712" stroke="#4b5563" stroke-width="2" />
    <g fill="#e5e7eb">
        <circle cx="52" cy="62" r="2.4" />
        <circle cx="78" cy="34" r="1.2" />
        <circle cx="137" cy="48" r="1.7" />
        <circle cx="162" cy="88" r="1.1" />
        <circle cx="150" cy="139" r="2.8" />
        <circle cx="104" cy="168" r="1.3" />
        <circle cx="60" cy="146" r="1.8" />
        <circle cx="30" cy="106" r="1.2" />
        <circle cx="118" cy="22" r="0.9" />
        <circle cx="82" cy="180" r="0.9" />
    </g>
    <circle cx="100" cy="100" r="28" fill="none" stroke="#60a5fa" stroke-width="1.5" stroke-dasharray="5 5" />
    <text x="100" y="106" text-anchor="middle" fill="#93c5fd" font-size="17" font-weight="600">{{ $code }}</text>
</svg>
