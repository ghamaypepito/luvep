const assert=require('node:assert/strict');
const {buildSync}=require('esbuild'); const {JSDOM}=require('jsdom'); const Module=require('node:module'),path=require('node:path');
const dom=new JSDOM('<div id="root"></div>',{url:'https://luvep.test/admin/media-drive'});
for(const k of ['window','document','HTMLElement','Event','MouseEvent','File','FormData'])global[k]=dom.window[k];
Object.defineProperty(global,'navigator',{value:dom.window.navigator,configurable:true});
global.IS_REACT_ACT_ENVIRONMENT=true;
dom.window.HTMLDialogElement.prototype.showModal=function(){this.setAttribute('open','');}; dom.window.HTMLDialogElement.prototype.close=function(){this.removeAttribute('open');};
const React=require('react'),{act}=React,{createRoot}=require('react-dom/client');
const requests=[]; let shares=[], denyAttach=false, holdUpload=null, permission='viewer',denyUpload=false,availableFiles=[{id:7,folder_id:1,name:'Approved source.pdf',mime:'application/pdf',size:200,status:'Approved',download_url:'/private/7',preview_url:'/private/7?inline=1'}];
const folder={id:1,root_id:1,parent_id:null,name:'Client files',sharing:'private',client:{id:42,type:'lead',name:'Synthetic Client'}};
const passports={...folder,id:2,parent_id:1,name:'Passports',file_count:0};
let showPassports=false;
const axios={isCancel:()=>false,get:async(url,options={})=>{requests.push({method:'get',url,options}); if(url.includes('/shared/'))return {data:{folder,folders:[],breadcrumbs:[],files:{data:availableFiles,current_page:1,last_page:1},permission}};
 if(url.endsWith('/clients'))return{data:{clients:[folder.client]}};
 if(url.endsWith('/destinations'))return{data:{folders:[{id:1,path:'Client files'},{id:2,path:'Client files / Passports'}]}};
 if(url.endsWith('/folders')){
  if(!options.params?.folder_id)return{data:{folders:{data:[folder],current_page:1,last_page:1}}};
  const inside=options.params.folder_id===2;
  return{data:{folder:inside?passports:folder,root:folder,folders:showPassports&&!inside?[passports]:[],breadcrumbs:inside?[folder]:[],files:{data:availableFiles.filter(f=>f.folder_id===options.params.folder_id),current_page:1,last_page:1},can_share:true}};
 }
 return{data:{shares}};
},post:async(url,data,options={})=>{requests.push({method:'post',url,data,options}); if(url.endsWith('/files')){ if(holdUpload) await holdUpload; options.onUploadProgress?.({loaded:50,total:100}); if(denyUpload)throw{response:{data:{message:'Try this upload again.'}}}; return{data:{file:{id:8,folder_id:1,name:'new.pdf',mime:'application/pdf',size:100,status:'StaffShared'}}}; }
 if(url.endsWith('/shares')){shares=[{id:3,...data,expires_at:'2099-01-01',url:'https://luvep.test/shared/media/synthetic'}];return{data:{share:shares[0]}};}
 if(url.endsWith('/attach')){if(denyAttach)throw{response:{data:{message:'Attachment could not be saved.'}}};return{data:{attached:1}};} if(url.endsWith('/verify'))return{data:{verified:true}}; return{data:{message:'If invited, a code was sent.',resend_after:60}};
},delete:async url=>{requests.push({method:'delete',url});shares=shares.map(s=>({...s,revoked_at:new Date().toISOString()}));return{data:{}};},patch:async(url,data)=>{
 requests.push({method:'patch',url,data});
 if(url.endsWith('/files/move')){availableFiles=availableFiles.map(f=>data.file_ids.includes(f.id)?{...f,folder_id:2}:f);passports.file_count=data.file_ids.length;return{data:{moved:data.file_ids.length}};}
 if(url.endsWith('/files/7')){availableFiles=availableFiles.map(f=>f.id===7?{...f,name:data.name}:f);}
 return{data:{}};
}};
const inertia={Head:()=>null,router:{reload(){}},usePage:()=>({props:{auth:{user:{role:'admin'}}},url:'/admin/media-drive'})};
const output=buildSync({stdin:{contents:`export {default as Picker} from './resources/js/components/media/MediaPicker.jsx'; export {default as AttachButton} from './resources/js/components/media/MediaAttachButton.jsx'; export {default as Drive} from './resources/js/pages/media/Drive.jsx'; export {default as Shared} from './resources/js/pages/media/Shared.jsx';`,resolveDir:process.cwd(),loader:'jsx'},bundle:true,write:false,format:'cjs',platform:'node',jsx:'automatic',alias:{'@':path.resolve('resources/js')},external:['react','react/jsx-runtime','react-dom','axios','@inertiajs/react','sonner'],loader:{'.css':'empty'}}).outputFiles[0].text;
const loaded=new Module(path.resolve('media-drive.cjs'),module); loaded.filename=path.resolve('media-drive.cjs'); loaded.paths=module.paths; loaded.require=name=>name==='axios'?{...axios,default:axios}:name==='@inertiajs/react'?inertia:name==='sonner'?{toast:{success(){},error(){}}}:module.require(name); loaded._compile(output,loaded.filename);
const {Picker,Shared,Drive,AttachButton}=loaded.exports,root=createRoot(document.getElementById('root')); let generation=0;
const render=async(C,props)=>act(async()=>root.render(React.createElement(C,{...props,key:++generation})));
const button=text=>[...document.querySelectorAll('button')].find(n=>n.textContent.trim()===text);
const click=async n=>{assert.ok(n,'Requested control exists');await act(async()=>n.dispatchEvent(new MouseEvent('click',{bubbles:true})));};
const input=async(n,value)=>act(async()=>{Object.getOwnPropertyDescriptor(dom.window.HTMLInputElement.prototype,'value').set.call(n,value);n.dispatchEvent(new Event('input',{bubbles:true}));});
(async()=>{
 let selected=null;
 await render(Picker,{clientType:'lead',clientId:42,onClose(){},onSelect:files=>{selected=files;}});
 assert.ok(requests.some(r=>r.method==='get'&&r.options.params?.client_id===42),'Picker scopes requests to its client');
 await click(document.querySelector('[aria-label="Select Approved source.pdf"]')); await click(button('Use selected files'));
 assert.deepEqual(selected.map(f=>f.id),[7]); assert.equal(selected[0].status,'Approved'); assert.equal(requests.filter(r=>r.method==='post').length,0,'Selecting a file must not silently change review or duplicate the asset');
 await render(Picker,{clientType:'lead',clientId:42,maxFiles:1,onClose(){},onSelect(){}}); await click(button('Upload'));
 const fileInput=document.querySelector('input[type=file]');Object.defineProperty(fileInput,'files',{value:[new File(['synthetic'],'new.pdf',{type:'application/pdf'})],configurable:true});
 denyUpload=true; await act(async()=>fileInput.dispatchEvent(new Event('change',{bubbles:true}))); assert.match(document.body.textContent,/Try this upload again/);
 const firstUpload=requests.filter(r=>r.method==='post'&&r.url.endsWith('/files')).at(-1); assert.ok(firstUpload.data instanceof FormData);
 const retryKey=firstUpload.data.get('upload_key'); denyUpload=false; await click(button('Retry'));
 assert.equal(requests.filter(r=>r.method==='post'&&r.url.endsWith('/files')).at(-1).data.get('upload_key'),retryKey,'Retries reuse the asset key');
 assert.match(document.body.textContent,/Uploaded|Complete|Saved/);
 await render(Picker,{clientType:'lead',clientId:42,onClose(){},onSelect(){}});await click(button('Upload'));
 let finishUpload;holdUpload=new Promise(resolve=>{finishUpload=resolve;});
 const pendingInput=document.querySelector('input[type=file]');Object.defineProperty(pendingInput,'files',{value:[new File(['pending'],'pending.pdf',{type:'application/pdf'})],configurable:true});
 await act(async()=>pendingInput.dispatchEvent(new Event('change',{bubbles:true})));
 assert.equal(button('Media Drive').disabled,true,'Source switching is disabled while uploading so the queue cannot strand its parent');
 await act(async()=>{finishUpload();await holdUpload;});holdUpload=null;
 assert.equal(button('Media Drive').disabled,false);await click(button('Media Drive'));assert.equal(button('Cancel').disabled,false);


 let attached=false;denyAttach=true;
 await render(AttachButton,{clientId:42,checklistKey:'passport',onAttached:()=>{attached=true;}});await click(button('Media Drive / Upload'));
 await click(document.querySelector('[aria-label="Select Approved source.pdf"]'));await click(button('Use selected files'));
 assert.match(document.querySelector('dialog').textContent,/Attachment could not be saved/,'Save errors remain visible inside the picker');
 denyAttach=false;await click(button('Use selected files'));assert.equal(attached,true);assert.equal(document.querySelector('dialog'),null);
 dom.reconfigure({url:'https://luvep.test/admin/media-drive?folder=1'});
 await render(Drive,{can_share:true});await click(button('Share folder'));
 await input(document.querySelector('input[type=email]'),'client@example.test');
 const access=document.querySelector('select');await act(async()=>{Object.getOwnPropertyDescriptor(dom.window.HTMLSelectElement.prototype,'value').set.call(access,'editor');access.dispatchEvent(new Event('change',{bubbles:true}));});
 await click(button('Create sharing link'));assert.equal(shares[0].permission,'editor');assert.equal(shares[0].email,'client@example.test');assert.ok(button('Copy link'));
 await click(button('Revoke link'));assert.equal(requests.some(r=>r.method==='delete'),false,'Revoking needs an explicit confirmation');
 await click(button('Confirm revoke'));assert.equal(requests.at(-1).method,'get');assert.match(document.body.textContent,/Revoked/);
 await render(Shared,{verified:false,base:'/shared/media/synthetic',email_hint:'s•••@example.test'});
 assert.equal(document.querySelector('a[href="/private/7"]'),null); assert.equal(button('Upload'),undefined);
 await input(document.querySelector('input[type=email]'),'synthetic@example.test'); await click(button('Send verification code'));
 assert.equal(requests.at(-1).url,'/shared/media/synthetic/code'); assert.equal(requests.at(-1).data.email,'synthetic@example.test');
 await input(document.querySelector('input[autocomplete="one-time-code"]'),'123456'); await click(button('Verify & open folder'));
 assert.equal(requests.findLast(r=>r.url.endsWith('/verify')).data.code,'123456'); assert.ok(document.querySelector('a[href="/private/7"]'));
 assert.equal(document.querySelector('input[type=file]'),null,'Viewer has no upload control');
 permission='editor';await render(Shared,{verified:true,base:'/shared/media/synthetic',email_hint:'s•••@example.test'});assert.ok(document.querySelector('input[type=file]'),'Editor may upload');
 await render(Shared,{unavailable:'This link has expired.'}); assert.match(document.body.textContent,/expired/); assert.equal(document.querySelector('input'),null);
 dom.reconfigure({url:'https://luvep.test/admin/media-drive'});
 await render(Drive,{can_share:true});
 assert.ok(document.querySelector('.md-client-folders'));
 assert.match(document.querySelector('.md-client-folder-card').textContent,/Client files.*Synthetic Client/,'Custom folder titles retain the actual linked client name');
 assert.equal(document.querySelector('[aria-label="Grid view"]').getAttribute('aria-pressed'),'true','Client folders start in the reference grid');
 await click(document.querySelector('[aria-label="List view"]'));
 assert.ok(document.querySelector('.md-client-folders-list'),'The root List view changes the folder layout');
 await click(document.querySelector('.md-client-folder-card'));
 assert.ok(document.querySelector('.md-file-table'),'Files retain their own default list view');
 await click(document.querySelector('[aria-label="Grid view"]'));
 assert.ok(document.querySelector('.md-file-grid'));
 await click(button('All client folders'));
 assert.ok(document.querySelector('.md-client-folders-list'),'Root folder view survives a visit inside a folder');
 await click(button('Shared with clients'));
 assert.equal(requests.filter(r=>r.method==='get'&&r.url.endsWith('/folders')).at(-1).options.params.shared,1,'Shared view remains server-scoped');
 assert.equal(button('Shared with clients').getAttribute('aria-pressed'),'true');

 showPassports=true;
 dom.reconfigure({url:'https://luvep.test/admin/media-drive?folder=1'});
 await render(Drive,{can_share:true});
 assert.match(document.querySelector('.md-file-table tbody tr').textContent,/Passports.*0 documents/);
 await click(document.querySelector('[aria-label="Select Approved source.pdf"]'));
 await click(button('Move selected'));
 const destination=document.querySelector('dialog select');
 await act(async()=>{destination.value='2';destination.dispatchEvent(new Event('change',{bubbles:true}));});
 await click(button('Move files'));
 assert.deepEqual(requests.findLast(r=>r.url.endsWith('/files/move')).data,{file_ids:[7]});
 assert.equal(document.querySelector('[aria-label="Select Approved source.pdf"]'),null);
 assert.match(document.querySelector('.md-file-table tbody tr').textContent,/Passports.*1 document/);
 await click(document.querySelector('.md-subfolder-row button'));
 assert.equal(document.querySelector('h2').textContent,'Passports');
 await click(document.querySelector('[aria-label="Select Approved source.pdf"]'));
 await click(button('Rename file'));
 await input(document.querySelector('dialog input'),'Family member 1.pdf');
 await click(button('Save name'));
 assert.equal(requests.findLast(r=>r.method==='patch').data.name,'Family member 1.pdf');
 assert.ok(document.querySelector('[aria-label="Select Family member 1.pdf"]'));
 await click(button('Upload files'));
 const subfolderFiles=document.querySelector('dialog input[type=file]');
 Object.defineProperty(subfolderFiles,'files',{value:['Family member 2.pdf','Family member 3.pdf'].map(name=>new File(['synthetic'],name,{type:'application/pdf'}))});
 await act(async()=>subfolderFiles.dispatchEvent(new Event('change',{bubbles:true})));
 assert.equal(requests.filter(r=>r.method==='post'&&r.url==='/media-drive/api/folders/2/files').length,2);
 await click(button('Done'));
 await click(button('Back to All files'));
 assert.equal(document.querySelector('h2').textContent,'Client files');

 await act(async()=>root.unmount()); console.log('Media Drive UI: folder rows and counts, bulk move, rename, subfolder uploads, scoped selection, retry identity and Viewer/Editor controls verified.');
})().catch(async error=>{console.error(error);await act(async()=>root.unmount());process.exitCode=1;});
