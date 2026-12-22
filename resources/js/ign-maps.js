import maplibregl from 'maplibre-gl';
import 'maplibre-gl/dist/maplibre-gl.css';
import { directions, search, style } from './ign-geo.js';

window.crmMaps = { gl: maplibregl, provider: 'ign', directions, search, style };
