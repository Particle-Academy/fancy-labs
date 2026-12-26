import React, {useEffect} from 'react';
import {createRoot} from 'react-dom/client';
import {registerFancyPwa, useServiceWorker, usePwaUpdate, checkForUpdate} from '@particle-academy/fancy-pwa';

const build = import.meta.env.VITE_BUILD_TAG;
function App() {
  const sw = useServiceWorker();
  const update = usePwaUpdate({interval: Number(import.meta.env.VITE_PWA_POLL_INTERVAL)});
  useEffect(() => { void registerFancyPwa(); }, []);
  useEffect(() => {
    window.__pwa = {ready: true, build, registered: sw.registered, waiting: sw.waiting !== null,
      updateAvailable: update.updateAvailable, error: sw.error?.message ?? null,
      check: checkForUpdate, accept: update.reload};
  }, [sw.registered, sw.waiting, sw.error, update.updateAvailable, update.reload]);
  return React.createElement('main', null,
    React.createElement('h1', {'data-build': build}, build),
    React.createElement('label', null, 'Draft', React.createElement('input', {id: 'draft'})),
    React.createElement('button', {id: 'accept', disabled: !update.updateAvailable, onClick: update.reload}, 'Apply update'),
    React.createElement('output', {id: 'update'}, update.updateAvailable ? 'Update waiting' : 'Current'));
}
createRoot(document.getElementById('app')).render(React.createElement(App));
