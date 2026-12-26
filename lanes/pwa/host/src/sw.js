import {precache, registerRoute, cacheFirst, cacheNames} from '@particle-academy/fancy-pwa/sw';

precache(['/', '/manifest.webmanifest']);
registerRoute((request) => new URL(request.url).origin === self.location.origin,
  cacheFirst({cacheName: cacheNames.precache}));
