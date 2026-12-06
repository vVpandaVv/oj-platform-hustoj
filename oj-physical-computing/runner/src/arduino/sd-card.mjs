/** Bounded, volatile 16 MiB FAT16 SDHC card. It never reads or writes a host path. */
export function createSdCard(record=()=>{}){
 const disk=new Uint8Array(16*1024*1024),v=new DataView(disk.buffer),sector=512;
 disk.set([0xeb,0x3c,0x90]);disk.set(new TextEncoder().encode('OJSDCARD'),3);v.setUint16(11,512,true);disk[13]=1;v.setUint16(14,1,true);disk[16]=2;v.setUint16(17,512,true);v.setUint16(19,32768,true);disk[21]=0xf8;v.setUint16(22,128,true);v.setUint16(24,32,true);v.setUint16(26,64,true);disk[36]=0x80;disk[38]=0x29;v.setUint32(39,0x4f4a5344,true);disk.set(new TextEncoder().encode('OJ LAB CARD'),43);disk.set(new TextEncoder().encode('FAT16   '),54);disk[510]=0x55;disk[511]=0xaa;
 for(const start of [1,129])disk.set([0xf8,0xff,0xff,0xff],start*sector);
 let idle=true,command=[],queue=[],writing=null;
 function deselect(){command=[];queue=[];if(writing&&writing.data.length===0)writing=null;}
 function transfer(byte){
  if(queue.length)return queue.shift();
  if(writing){if(!writing.started){if(byte===0xfe)writing.started=true;return 255;}writing.data.push(byte);if(writing.data.length===514){const offset=writing.block*sector;if(offset<0||offset+512>disk.length)throw Error('SD address out of range.');disk.set(writing.data.slice(0,512),offset);record('SD W '+writing.block+'\n');writing=null;queue=[5,255];}return 255;}
  if(!command.length&&(byte&0xc0)!==0x40)return 255;command.push(byte);if(command.length<6)return 255;
  const cmd=command[0]&63,arg=((command[1]*0x1000000)+(command[2]<<16)+(command[3]<<8)+command[4])>>>0;command=[];
  const block=()=>{if(arg*512+512>disk.length)throw Error('SD address out of range.');return Array.from(disk.slice(arg*512,arg*512+512));};
  if(cmd===0){idle=true;queue=[1];}
  else if(cmd===8)queue=[idle?1:0,0,0,1,0xaa];
  else if(cmd===55)queue=[idle?1:0];
  else if(cmd===41){idle=false;queue=[0];}
  else if(cmd===58)queue=[idle?1:0,0xc0,0xff,0x80,0];
  else if(cmd===16||cmd===59)queue=[0];
  else if(cmd===13)queue=[0,0];
  else if(cmd===9){const csd=new Uint8Array(16);csd[0]=0x40;csd[5]=9;csd[9]=31;csd[10]=0x7f;csd[14]=1;csd[15]=255;queue=[0,255,0xfe,...csd,255,255];}
  else if(cmd===17){record('SD R '+arg+'\n');queue=[0,255,0xfe,...block(),255,255];}
  else if(cmd===24){block();writing={block:arg,started:false,data:[]};queue=[0];}
  else queue=[4];
  return 255;
 }
 return {transfer,deselect,disk};
}
