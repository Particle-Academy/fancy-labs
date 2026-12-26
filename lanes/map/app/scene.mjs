// What the consumer shows, shared by the browser page and the server render.
// All places are made up. Zoom 4 makes the world 4096 px wide, so 11.25 degrees
// of longitude is 128 px, and 11.178401873711785 degrees north is 128 px up.
export const VIEW = { center: { lat: 0, lng: 0 }, zoom: 4 };

export const MARKERS = [
    { id: 'harbour', position: { lat: 0, lng: 0 }, label: 'Old Harbour', icon: 'H', data: { berths: 12 } },
    { id: 'mill', position: { lat: 0, lng: -11.25 }, label: 'Red Mill', icon: 'M', data: { floors: 3, open: true } },
    { id: 'quarry', position: { lat: 11.178401873711785, lng: 11.25 }, label: 'Grey Quarry', icon: 'Q', color: '#b91c1c' },
    { id: 'lighthouse', position: { lat: 0, lng: 22.5 }, label: 'Far Lighthouse', icon: 'L' },
];

export const LABEL = 'Lab island map';
