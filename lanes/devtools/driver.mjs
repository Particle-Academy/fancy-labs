import {readFile,writeFile,stat} from 'node:fs/promises';
import {createServer} from 'node:http';
import path from 'node:path';
import {pathToFileURL} from 'node:url';

const job=JSON.parse(await readFile(process.argv[2],'utf8'));
const spec=JSON.parse(await readFile(job.scenarios,'utf8'));
const result={themes:{},console_errors:[],external_requests:[],errors:[]};
const directory=path.resolve(job.fixture.dir,'dist');
const colours={background:'--fancy-surface-dark',text:'--fancy-text-dark',border:'--fancy-border-dark',muted:'--fancy-text-muted-dark',error:'--fancy-error-dark'};
let browser,server;
try{
  server=createServer(async(req,res)=>{
    try{
      const pathname=decodeURIComponent(new URL(req.url,'http://127.0.0.1').pathname);
      if(pathname==='/favicon.ico'){res.writeHead(204);res.end();return;}
      const file=path.resolve(directory,pathname==='/'?'index.html':'.'+pathname);
      if(!file.startsWith(directory+path.sep)||!(await stat(file)).isFile()){res.writeHead(404);res.end();return;}
      const type={'.html':'text/html','.js':'text/javascript','.css':'text/css','.json':'application/json','.svg':'image/svg+xml'}[path.extname(file)]??'application/octet-stream';
      res.writeHead(200,{'Content-Type':type,'Cache-Control':'no-store'});res.end(await readFile(file));
    }catch{res.writeHead(404);res.end();}
  });
  await new Promise((resolve,reject)=>{server.once('error',reject);server.listen(0,'127.0.0.1',resolve);});
  const base='http://127.0.0.1:'+server.address().port;
  const {chromium}=await import(pathToFileURL(job.playwright).href);
  browser=await chromium.launch({headless:true,...(job.executablePath?{executablePath:job.executablePath}:{})});
  for(const theme of ['light','dark']){
    const context=await browser.newContext({viewport:{width:job.width,height:job.height}});
    try{
      const page=await context.newPage();page.setDefaultTimeout(job.ready_timeout);
      const diagnostic=message=>{if(result.console_errors.length>=job.max_console_entries){if(!result.errors.includes('Console evidence exceeded configured capacity'))result.errors.push('Console evidence exceeded configured capacity');return;}result.console_errors.push(message);};
      page.on('console',msg=>{if(msg.type()==='error')diagnostic(msg.text());});
      page.on('pageerror',error=>diagnostic(error.message));
      page.on('request',request=>{if(!request.url().startsWith(base+'/')&&!request.url().startsWith('data:')){if(result.external_requests.length>=job.max_console_entries){if(!result.errors.includes('External request evidence exceeded configured capacity'))result.errors.push('External request evidence exceeded configured capacity');}else result.external_requests.push(request.url());}});
      await page.goto(base,{waitUntil:'networkidle'});await page.waitForFunction(()=>window.__lab);
      if(theme==='light')result.initial_panels=await page.locator('[data-fancy-devtools="root"]').count();
      await page.evaluate(({theme,palette,colours})=>{document.documentElement.classList.toggle('dark',theme==='dark');document.body.style.backgroundColor=theme==='dark'?'rgb(5,8,12)':'rgb(250,250,250)';for(const [key,colour]of Object.entries(palette))document.documentElement.style.setProperty(colours[key],colour);window.__lab.mount();},{theme,palette:spec.palettes[theme],colours});
      await page.locator('[data-fancy-devtools="launcher"]').waitFor({state:'visible'});
      const o={launcher:await page.locator('[data-fancy-devtools="launcher"]').count(),host_background:await page.evaluate(()=>getComputedStyle(document.body).backgroundColor)};
      await page.locator('[data-fancy-devtools="launcher"]').click();await page.locator('[data-fancy-devtools="panel"]').waitFor();o.panels=await page.locator('[data-fancy-devtools="panel"]').count();
      await page.evaluate(()=>window.__lab.seed());await page.locator('[data-problem-id]').first().waitFor();
      o.problem_titles=await page.locator('[data-problem-id] strong').allTextContents();await page.getByRole('button',{name:'Acknowledge',exact:true}).click();
      o.acknowledged=await page.evaluate(()=>window.__lab.bridge.getProblems().problems.find(p=>p.title==='Lab structured problem')?.acknowledged===true);
      await page.getByRole('button',{name:/^activity/i}).click();await page.waitForFunction(()=>document.querySelector('.fdt-content')?.textContent.includes('lab: proposed change'));o.activity_text=await page.locator('.fdt-content').innerText();
      await page.evaluate(()=>window.__lab.adapters());await page.getByRole('button',{name:/^adapters/i}).click();await page.locator('.fdt-adapter').first().waitFor();
      const adapters=await page.evaluate(()=>window.__lab.bridge.getSnapshot().adapters);
      o.adapters=adapters.map(a=>a.id);o.adapter_text=await page.locator('.fdt-content').innerText();o.adapter_error=adapters.find(a=>a.id==='broken')?.summary?.error;o.query=adapters.find(a=>a.id==='fancy-query');o.timeline_events=adapters.find(a=>a.id==='timeline')?.records?.map(r=>r.event);
      o.bridge=await page.evaluate(()=>window.__lab.bridge.getSnapshot());o.store_export=await page.evaluate(()=>window.__lab.store.exportSnapshot());
      await page.evaluate(()=>window.__lab.unregister());o.after_unregister=await page.evaluate(()=>window.__lab.bridge.getSnapshot().adapters.map(a=>a.id));
      await page.evaluate(()=>window.__lab.bridge.clear());o.after_clear=await page.evaluate(()=>({problems:window.__lab.bridge.getProblems().problems,activity:window.__lab.bridge.getActivity().activity}));
      await page.evaluate(()=>window.__lab.diagnostics());o.browser_titles=await page.evaluate(()=>window.__lab.bridge.getProblems().problems.map(p=>p.title));
      await page.evaluate(()=>window.__lab.cleanupDiagnostics());o.after_diagnostics_cleanup=await page.evaluate(()=>window.__lab.bridge.getProblems().problems.map(p=>p.title));
      await page.evaluate(()=>window.__lab.breakRender());await page.locator('[data-lab-fallback]').waitFor();await page.waitForFunction(()=>window.__lab.bridge.getProblems().problems.some(p=>p.source==='react'&&p.title==='Lab render failure'));o.fallback_text=await page.locator('[data-lab-fallback]').innerText();
      o.render_problems=await page.evaluate(()=>window.__lab.bridge.getProblems().problems.filter(p=>p.source==='react').map(p=>({source:p.source,title:p.title})));
      await page.getByRole('button',{name:/^problems/i}).click();await page.locator('.fdt-error').first().waitFor();
      o.palette=await page.evaluate(()=>({background:getComputedStyle(document.querySelector('.fdt-panel')).backgroundColor,text:getComputedStyle(document.querySelector('.fdt-panel')).color,border:getComputedStyle(document.querySelector('.fdt-panel')).borderColor,muted:getComputedStyle(document.querySelector('.fdt-header span')).color,error:getComputedStyle(document.querySelector('.fdt-problem.fdt-error')).borderLeftColor}));
      o.wrapper_background=await page.evaluate(()=>{document.querySelector('#panel-wrapper').style.setProperty('--fancy-surface-dark','rgb(255,0,0)');return getComputedStyle(document.querySelector('.fdt-panel')).backgroundColor;});
      o.override_background=await page.evaluate(colour=>{document.documentElement.style.setProperty('--fdt-bg',colour);return getComputedStyle(document.querySelector('.fdt-panel')).backgroundColor;},spec.override_background);
      o.fallback_background=await page.evaluate(colours=>{document.documentElement.style.removeProperty('--fdt-bg');for(const key of Object.values(colours))document.documentElement.style.removeProperty(key);document.querySelector('#panel-wrapper').style.removeProperty('--fancy-surface-dark');return getComputedStyle(document.querySelector('.fdt-panel')).backgroundColor;},colours);
      result.themes[theme]=o;
    }finally{await context.close();}
  }
}catch(error){result.errors.push(error.stack??String(error));process.exitCode=1;}
finally{
  try{await browser?.close();}catch(error){result.errors.push('Browser shutdown: '+error.message);process.exitCode=1;}
  if(server)await new Promise(resolve=>server.close(resolve));
  await writeFile(process.argv[3],JSON.stringify(result,null,2));
}
