/**
 * `kit:Map`: fancy-map with its OSM/Leaflet provider, tiles from the host's own
 * local fixture (`/tiles/{z}/{x}/{y}.png`), so a run never reaches a tile CDN.
 *
 * Leaflet is fancy-map's OPTIONAL peer: the host has to install it, and it is
 * third-party code the lab has not been approved to add. Until it is, this
 * island fails visibly (fancy-map's own onError path) rather than being faked:
 * the run reports a broken Map, which is the truth about this host.
 */
import { useMemo, useState } from 'react';
import { Map, type MapView } from '@particle-academy/fancy-map';
import { leafletProvider } from '@particle-academy/fancy-map/leaflet';

// Built when a Map renders, never at module load: coverage counts a package as
// loaded when one of its functions RUNS, and a provider built at import time
// would credit fancy-map on every page of every site.
export function KitMap({ p }: { p: { lat: number; lng: number; zoom?: number; label: string; markers?: { id: string; lat: number; lng: number; label: string }[] } }) {
    const provider = useMemo(() => leafletProvider({ tileUrl: '/tiles/{z}/{x}/{y}.png', attribution: 'Local test tiles' }), []);
    const [view, setView] = useState<MapView>({ center: { lat: Number(p.lat), lng: Number(p.lng) }, zoom: Number(p.zoom ?? 15) });
    const [error, setError] = useState<string | null>(null);
    const markers = (p.markers ?? []).map((m) => ({ id: m.id, position: { lat: m.lat, lng: m.lng }, label: m.label }));

    return (
        <div>
            <Map
                provider={provider}
                view={view}
                onViewChange={setView}
                markers={markers}
                onError={(e) => setError(e instanceof Error ? e.message : String(e))}
                aria-label={p.label}
                style={{ width: '100%', height: 320 }}
            />
            {error ? <p role="alert" data-kit-map-error="">{`Map unavailable: ${error}`}</p> : null}
        </div>
    );
}
