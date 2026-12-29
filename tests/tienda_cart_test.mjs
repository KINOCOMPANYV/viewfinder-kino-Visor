import {readFileSync} from 'node:fs';
import vm from 'node:vm';
import assert from 'node:assert/strict';
const read = p => readFileSync(new URL('../'+p,import.meta.url),'utf8');
const js = read('assets/js/tienda.js');
const html = read('templates/client/tienda.php');
for (const [,id] of js.matchAll(/\$\('(tn\w+)'\)/g)) assert.ok(html.includes('id="'+id+'"'), id);
const items = [{sku:'312-2',qty:3},{sku:'312-3',qty:1}];
for (const mode of ['normal','offline','missing']) {
    const nodes = {}, storage=JSON.stringify(items);
    let shared='';
    function node(id) {
        return nodes[id] ??= {
            classList:{toggle(){},contains:()=>false}, options:[], children:[], add(){},
            querySelectorAll:()=>[], setAttribute(){}, closest(){return this},
            addEventListener(ev,fn){this[ev]=fn}, insertAdjacentHTML(){},
        };
    }
    const context = {
        document:{getElementById:node,querySelectorAll:()=>[],addEventListener(){}},
        window:{matchMedia:()=>({matches:false}),addEventListener(){},open(url){shared=decodeURIComponent(url)}},
        localStorage:{getItem:()=>storage,setItem(){throw Error('No cambiar carrito')}},
        URLSearchParams, location:{search:''},
        async fetch(url) {
            if(mode==='offline') throw Error('offline');
            const result = {facets:{brands:[],cats:[]},items:items.slice(0,mode==='missing'?1:2).map((x,i)=>({...x,price:i?0:120000}))};
            return {ok:true,json:async()=>result};
        }
    };
    vm.runInNewContext(js,context);
    await new Promise(resolve=>setImmediate(resolve));
    node('tnNext').click();
    if(mode==='normal') {
        assert.ok(shared.includes('3 × 312-2') && shared.includes('1 × 312-3'));
        assert.ok(shared.includes('parcial') && shared.includes('360.000'));
    } else assert.equal(shared,'');
    console.log('OK',mode);
}
