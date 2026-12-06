export class LocalStore {
    constructor(prefix){this.prefix=prefix;this.db=null;}
    async open(){if(this.db)return this.db;this.db=await new Promise((resolve,reject)=>{const r=indexedDB.open('oj-os-lab',1);r.onupgradeneeded=()=>r.result.createObjectStore('records',{keyPath:'key'});r.onsuccess=()=>resolve(r.result);r.onerror=()=>reject(new Error('브라우저 저장소를 열 수 없습니다. 파일 내보내기를 이용하세요.'));});return this.db;}
    async transaction(mode,fn){const db=await this.open();return new Promise((resolve,reject)=>{const tx=db.transaction('records',mode),store=tx.objectStore('records');let value;const r=fn(store);if(r)r.onsuccess=()=>{value=r.result;};tx.oncomplete=()=>resolve(value);tx.onerror=()=>reject(new Error('브라우저 저장 공간을 확인하세요. 파일 내보내기를 이용하세요.'));});}
    async put(name,project,server=null,clientId=null){return this.transaction('readwrite',store=>store.put({key:this.prefix+':'+name,name,project,server,clientId,updatedAt:new Date().toISOString()}));}
    async get(name){return this.transaction('readonly',store=>store.get(this.prefix+':'+name));}
    async list(){return (await this.transaction('readonly',store=>store.getAll())).filter(x=>x.key.startsWith(this.prefix+':')).sort((a,b)=>b.updatedAt.localeCompare(a.updatedAt));}
    async remove(name){return this.transaction('readwrite',store=>store.delete(this.prefix+':'+name));}
    async clear(){for(const record of await this.list())await this.remove(record.name);}
}
export class RemoteStore {
    constructor(config){this.config=config;}
    async request(path,method='GET',body){if(!this.config.restUrl)throw new Error('미리보기에서는 로컬 저장·파일 내보내기를 이용하세요.');const response=await fetch(new URL(path,this.config.restUrl),{method,credentials:'same-origin',headers:{'X-WP-Nonce':this.config.nonce,'Content-Type':'application/json'},body:body?JSON.stringify(body):undefined});let data;try{data=await response.json();}catch{throw new Error('서버 응답을 읽지 못했습니다. 로컬 기록을 보관하세요.');}if(!response.ok)throw new Error(data.message??'서버 요청에 실패했습니다.');return data;}
}
