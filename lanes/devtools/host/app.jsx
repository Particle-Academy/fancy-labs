import React, {useState} from 'react';
import {createRoot} from 'react-dom/client';
import {createDevtoolsStore, FancyDevtools, FancyDevtoolsBoundary, createDevtoolsBridgeAdapter, installBrowserDiagnostics, createQueryAdapter, createTimelineAdapter} from '@particle-academy/fancy-devtools';
import '@particle-academy/fancy-devtools/styles.css';

const store=createDevtoolsStore({maxEvents:20});
const bridge=createDevtoolsBridgeAdapter(store);
const root=createRoot(document.getElementById('fixture'));
let breakRender, unregisterGood, cleanupDiagnostics;
function Broken(){throw new Error('Lab render failure');}
function App(){
  const [crash,setCrash]=useState(false);breakRender=()=>setCrash(true);
  return <><main><h1>Consumer</h1><FancyDevtoolsBoundary store={store} fallback={<p data-lab-fallback>Lab fallback</p>}>{crash?<Broken/>:<p>Application is running.</p>}</FancyDevtoolsBoundary></main><div id="panel-wrapper"><FancyDevtools store={store}/></div></>;
}
window.__lab={store,bridge,mount:()=>root.render(<App/>),breakRender:()=>breakRender(),
  seed(){store.setEnvironment({package:'consumer',apiKey:'lab-secret-canary',nested:{authorization:'lab-secret-canary'}});store.report({severity:'error',source:'lab',title:'Lab structured problem',detail:{credentials:{password:'lab-secret-canary'}}});store.activity({source:'lab',action:'proposed change',detail:{cookie:'lab-secret-canary'}});},
  async adapters(){
    unregisterGood=store.registerAdapter({id:'good',label:'Good adapter',snapshot:()=>({summary:{ready:true}})});
    store.registerAdapter({id:'broken',label:'Broken adapter',snapshot:()=>{throw new Error('Lab adapter failure');}});
    store.registerAdapter(createQueryAdapter({getQueryCache:()=>({getAll:()=>[
      {queryHash:'first',queryKey:['first'],state:{status:'success',fetchStatus:'fetching',dataUpdatedAt:1},getObserversCount:()=>2,isStale:()=>true},
      {queryHash:'second',queryKey:['second'],state:{status:'error',fetchStatus:'idle',dataUpdatedAt:2},getObserversCount:()=>1,isStale:()=>false}
    ]})}));
    const timeline=createTimelineAdapter({id:'timeline',label:'Timeline',maxEvents:2});
    store.registerAdapter(timeline.adapter);for(const event of ['old','middle','last'])timeline.record(event,{token:'lab-secret-canary'});
    await bridge.refreshAdapters();
  },
  async unregister(){unregisterGood();await bridge.refreshAdapters();},
  diagnostics(){store.clear();cleanupDiagnostics=installBrowserDiagnostics(store);window.dispatchEvent(new ErrorEvent('error',{message:'Lab browser event',error:new Error('Lab browser event')}));window.dispatchEvent(new PromiseRejectionEvent('unhandledrejection',{promise:Promise.resolve(),reason:new Error('Lab promise rejection')}));},
  cleanupDiagnostics(){cleanupDiagnostics();window.dispatchEvent(new ErrorEvent('error',{message:'Lab after cleanup',error:new Error('Lab after cleanup')}));}
};
document.body.style.margin='16px';
