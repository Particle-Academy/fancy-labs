import assert from 'node:assert/strict';
import {readFile,writeFile,appendFile} from 'node:fs/promises';
import {fileURLToPath} from 'node:url';
const root=fileURLToPath(new URL('../../storage/framework/testing/site-v3-images/',import.meta.url));
const fonts=JSON.parse(await readFile(root+'font-browser/evidence.json','utf8')),v3=JSON.parse(await readFile(root+'browser/evidence.json','utf8'));
assert.equal(fonts.status,'PASS');assert.equal(v3.status,'PASS');
const summary={status:'PASS',platform:process.platform,chromium:fonts.chromium,packages:fonts.packages,decodedFiles:fonts.observations.flatMap(o=>o.received),
 nativeRefusals:fonts.refusals.map(r=>({kind:r.kind,code:r.code})),offOrigin:fonts.offOrigin,
 premium:v3.screenshots.filter(s=>s.case==='premium').map(s=>({width:s.width,scrollWidth:s.scrollWidth,hero:s.hero,fonts:s.fontGlyphs,responses:s.fontResponses}))};
await writeFile(root+'font-summary.json',JSON.stringify(summary,null,2)+'\n');
console.log(JSON.stringify(summary));
if(process.env.GITHUB_STEP_SUMMARY)await appendFile(process.env.GITHUB_STEP_SUMMARY,'\nFont and v3 geometry evidence\n\n```json\n'+JSON.stringify(summary,null,2)+'\n```\n');
