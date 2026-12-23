#!/usr/bin/env node
// Тестовая поставка двух официальных SDK для проверки перехода, не установщик Notes.
import {execFileSync} from 'node:child_process';
import {createHash} from 'node:crypto';
import {mkdirSync,readFileSync,writeFileSync} from 'node:fs';
import {join,resolve} from 'node:path';

const registry='https://registry.npmjs.org/';
const name='@matrix-org/matrix-sdk-crypto-wasm';
const paths=['index.mjs','pkg/matrix_sdk_crypto_wasm_bg.js','pkg/matrix_sdk_crypto_wasm_bg.wasm','LICENSE'];
const oldHashes=['3fd47497d3cd98e9084474cc200917b0b3192376b80fef1f9338e4b194c17599','1ed396770c0d9607071808c2dbe68c0e509e4296b4369e6c613ef4e560efbbb5','e6fc166a85fc6aef11d67228768a2d61f964e22e37d218f237ce13641c76522d','0d542e0c8804e39aa7f37eb00da5a762149dc682d7829451287e11b938e94594'];

const output=resolve(process.argv[2]||'');
if(!process.argv[2]) throw Error('Требуется новый временный каталог испытаний');
mkdirSync(output,{mode:0o700});
const provenance=[];
const npm=(...args)=>execFileSync('npm',[...args,'--registry',registry],{encoding:'utf8',timeout:120000});
for(const version of ['18.9.0','19.3.1']){
    const directory=join(output,version);
    mkdirSync(directory);
    const dist=JSON.parse(npm('view',name+'@'+version,'dist','--json'));
    if(!dist.integrity?.startsWith('sha512-') || new URL(dist.tarball).origin !== new URL(registry).origin)
        throw Error('Официальный registry не предоставил ожидаемую целостность SHA-512');
    const [packed]=JSON.parse(npm('pack',name+'@'+version,'--ignore-scripts','--json','--pack-destination',directory));
    if(packed.version!==version || packed.name!==name || packed.integrity!==dist.integrity)
        throw Error('Не совпала идентичность или целостность официального пакета');
    const tarball=join(directory,packed.filename);
    const actual='sha512-'+createHash('sha512').update(readFileSync(tarball)).digest('base64');
    if(actual!==dist.integrity)throw Error('Не совпал SHA-512 скачанного tarball');
    execFileSync('tar',['-xzf',tarball,'-C',directory]);
    const packageRoot=join(directory,'package');
    const meta=JSON.parse(readFileSync(join(packageRoot,'package.json'),'utf8'));
    if(meta.name!==name||meta.version!==version)throw Error('Не совпали метаданные содержимого пакета');
    const sha256=Object.fromEntries(paths.map(path=>[
        path,createHash('sha256').update(readFileSync(join(packageRoot,path))).digest('hex')
    ]));
    if(version==='18.9.0' && paths.some((path,i)=>sha256[path]!==oldHashes[i]))
        throw Error('Старый SDK не соответствует исходным закреплённым SHA-256');
    provenance.push({name,version,registry,tarball:dist.tarball,integrity:actual,sha256,license:meta.license});
}
writeFileSync(join(output,'provenance.json'),JSON.stringify(provenance,null,2)+'\n',{flag:'wx'});
console.log(JSON.stringify(provenance,null,2));
