import {ipv4} from './model.js?ver=2.0.0-rc.5';
import {ipv6} from './ipv6-address.js?ver=2.0.0-rc.5';
const enc=new TextEncoder(),u16=(b,o,n)=>new DataView(b.buffer).setUint16(o,n),u32=(b,o,n)=>new DataView(b.buffer).setUint32(o,n>>>0);
const join=(...arrays)=>{const b=new Uint8Array(arrays.reduce((sum,a)=>sum+a.length,0));let offset=0;for(const a of arrays){b.set(a,offset);offset+=a.length;}return b;};
function nameBytes(name){return Uint8Array.from([...String(name).replace(/\.$/,'').split('.').flatMap(s=>{const b=enc.encode(s).slice(0,63);return [b.length,...b];}),0]);}
function address6(value){const parts=ipv6(value).split('::'),left=parts[0]?parts[0].split(':'):[],right=parts[1]?parts[1].split(':'):[],b=new Uint8Array(16);[...left,...Array(8-left.length-right.length).fill('0'),...right].forEach((v,i)=>u16(b,i*2,parseInt(v,16)));return b;}
// Shared by modeled TCP byte counts and the synthetic packet capture.
export function encodeDNSMessage(p){
    const d=p.dns,types={A:1,AAAA:28,CNAME:5,MX:15,TXT:16},question=join(nameBytes(d.name),new Uint8Array(4)),head=new Uint8Array(12),records=[];
    u16(question,question.length-4,types[d.type||'A']||1);u16(question,question.length-2,1);
    u16(head,0,Number(String(p.job||'').replace(/\D/g,''))&65535);u16(head,2,d.kind==='answer'?0x8400|(d.rcode==='NXDOMAIN'?3:0):0x0100);u16(head,4,1);
    if(d.kind==='answer')for(const r of d.answers||[]){
        let data;
        if(r.type==='A'){data=new Uint8Array(4);u32(data,0,ipv4(r.value));}
        else if(r.type==='AAAA')data=address6(r.value);
        else if(r.type==='TXT'){const b=enc.encode(r.value).slice(0,255);data=Uint8Array.from([b.length,...b]);}
        else if(r.type==='MX'){const m=/^(\d+)\s+(.+)$/.exec(r.value),pref=new Uint8Array(2);u16(pref,0,m?Number(m[1]):10);data=join(pref,nameBytes(m?m[2]:r.value));}
        else data=nameBytes(r.value);
        const h=new Uint8Array(10);u16(h,0,types[r.type]);u16(h,2,1);u32(h,4,r.ttl);u16(h,8,data.length);records.push(join(nameBytes(r.name),h,data));
    }
    u16(head,6,records.length);return join(head,question,...records);
}
