import "./share-buttons.js";
import "./toggle-list-item.js";
import "./wireui-multiselect-search.js";
import "../css/toast.css";

import "./../../vendor/power-components/livewire-powergrid/resources/js/powergrid.js";
import "./powergrid-responsive.js";
import "./control-labels.js";

//@formatter:off
import flatpickr from "flatpickr";
flatpickr.l10ns.default.firstDayOfWeek = 1;
window.flatpickr = flatpickr;
//@formatter:on

import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import 'leaflet.fullscreen';
import 'leaflet.fullscreen/dist/Control.FullScreen.css';
import 'leaflet-control-geocoder/dist/Control.Geocoder.css';
import Geocoder from 'leaflet-control-geocoder';
window.L = L;
window.L.Control.Geocoder = Geocoder;

// Fix Leaflet marker icon paths for Vite
import markerIcon2x from 'leaflet/dist/images/marker-icon-2x.png';
import markerIcon from 'leaflet/dist/images/marker-icon.png';
import markerShadow from 'leaflet/dist/images/marker-shadow.png';

delete L.Icon.Default.prototype._getIconUrl;
L.Icon.Default.mergeOptions({
	iconRetinaUrl: markerIcon2x,
	iconUrl: markerIcon,
	shadowUrl: markerShadow,
});

// "Share your year" on the year in review: only loaded on that page
const yearCardsRoot = document.getElementById('year-cards');
if (yearCardsRoot) {
	import('./year-cards/index.js').then((module) => module.default(yearCardsRoot));
}
