<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Lab\Certify\FixtureCandidateHistory;
use Illuminate\Support\Facades\File;

/** Tiny local packages and finite native operations; no build, install, provider or browser. */
final class NodeRootFixture
{
    public const COMMIT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public static function make(string $root, string $original, string $repo = 'fancy-flow', string $name = '@particle-academy/fancy-flow'): array
    {
        $lab = $root.'/lab';
        File::ensureDirectoryExists($lab.'/lanes/node');
        foreach (['fixture-entry.mjs', 'fixture-strict.mjs', 'fixture-loader.mjs', 'flow-coverage.mjs'] as $file) {
            copy($original.'/lanes/node/'.$file, $lab.'/lanes/node/'.$file);
        }
        $base = $root.'/candidates/install/runtime';
        $auto = '@particle-academy/fancy-auto-common';
        foreach ([$name, $auto] as $package) {
            File::ensureDirectoryExists($base.'/node_modules/'.$package);
            File::put($base.'/node_modules/'.$package.'/package.json', json_encode(['name' => $package, 'version' => '1.0.0', 'type' => 'module',
                'exports' => ['.' => './index.mjs', './engine' => './index.mjs']], JSON_THROW_ON_ERROR));
        }
        $module = <<<'JS'
            import fs from 'node:fs';
            export function version(){return '1.0.0'}
            export function run(schema){
              if(schema.metadata?.mode==='crash')throw Error('native run crashed');
              return {ok:true,errors:[],warnings:[],paused:false,paused_detail:null,outputs:{start:{ran:true}},unsupported:[],snapshots:[],snapshots_omitted:0};
            }
            export const Agent={version,validate:d=>d.invalid?[{message:'invalid'}]:[],async write(d,path){
              if(d.crash)throw Error('native write crashed');
              if(!d.missing)fs.writeFileSync(path,'root wrote this document');
            }};
            JS;
        File::put($base.'/node_modules/'.$name.'/index.mjs', $module);
        File::put($base.'/node_modules/'.$auto.'/index.mjs', 'export const unrelated = true;');
        $lock = ['packages' => ['node_modules/'.$name => ['version' => '1.0.0', 'integrity' => 'sha512-unit', 'dependencies' => [$auto => '*']],
            'node_modules/'.$auto => ['version' => '1.0.0']]];
        File::put($base.'/package.json', '{"private":true,"type":"module"}');
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            File::put($base.'/'.$file, json_encode($lock, JSON_THROW_ON_ERROR));
        }
        $entry = ['ecosystem' => 'npm', 'name' => $name, 'version' => '1.0.0', 'commit' => self::COMMIT,
            'integrity' => 'sha512-unit', 'kind' => 'isolated-npm', 'path' => $root.'/candidates/install'];
        $entry['artifact'] = (new FixtureCandidateHistory($root.'/candidates'))->snapshot($entry);
        File::put($root.'/state.json', json_encode([$repo => $entry], JSON_THROW_ON_ERROR));
        $script = 'import {readFileSync} from "node:fs"; import {measureFlowExecution} from "./flow-coverage.mjs"; const flag=process.argv.find(x=>x.startsWith("--flabs-npm-base="));const base=flag.slice("--flabs-npm-base=".length);'
            .'const root='.json_encode($name).';const api=await import(root);const args=process.argv.slice(2);'
            .'const op=args[0]==="workbook"||args[0]==="deck"||args[0]==="document"?args[1]:args[0];'
            .'if(op==="version")console.log(JSON.stringify({name:root,version:api.version(),loaded_file:import.meta.resolve(root)}));'
            .'else if(op==="run"){const run=()=>api.run(JSON.parse(readFileSync(args[1],"utf8")).schema);'
            .'const measured=process.argv.includes("--flabs-measure-flow")?await measureFlowExecution(run,base):{value:run()};'
            .'console.log(JSON.stringify({...measured.value,flow_measurement:measured.measurement,flow_measurement_error:measured.measurement_error}));}'
            .'else if(op==="write"){const d=JSON.parse(readFileSync(args[2],"utf8"));const errors=api.Agent.validate(d);'
            .'if(errors.length)console.log(JSON.stringify({written:false,errors}));else{await api.Agent.write(d,args[3]);console.log(JSON.stringify({written:true,errors:[]}));}}';
        File::put($lab.'/lanes/node/flow-runner.mjs', $script);
        File::put($lab.'/lanes/node/doc-writer.mjs', $script);

        return ['lab' => $lab, 'base' => $base, 'entry' => $entry, 'root' => ['repo' => $repo, 'name' => $name, 'ecosystem' => 'npm', 'version' => '1.0.0', 'reference' => self::COMMIT]];
    }
}
