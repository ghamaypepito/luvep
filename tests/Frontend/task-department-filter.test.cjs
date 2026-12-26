const test = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const Module = require('node:module');
const {build} = require('esbuild');
const {JSDOM} = require('jsdom');
const dom = new JSDOM('<div id="root"></div>', {url:'https://luvep.test/admin/tasks'});
for (const key of ['window','document','HTMLElement','Event','MouseEvent']) global[key] = dom.window[key];
Object.defineProperty(global,'navigator',{value:dom.window.navigator,configurable:true});
global.IS_REACT_ACT_ENVIRONMENT=true;
const React=require('react');
const {act}=React;
const {createRoot}=require('react-dom/client');
test('Marketing filter selects only its tasks in every All Tasks view and can be cleared', async()=>{
 const bundle=await build({entryPoints:['resources/js/components/task-board/TaskBoardPage.jsx'],bundle:true,write:false,format:'cjs',platform:'node',jsx:'automatic',external:['react','react-dom','lucide-react'],alias:{'@':path.resolve('resources/js'),'@inertiajs/react':path.resolve('tests/Frontend/helpers/ep-inertia.cjs')},plugins:[{name:'board-children',setup(b){
  b.onResolve({filter:/^\.\/(KanbanBoard|CalendarView|ListView)$/},args=>({path:args.path,namespace:'view'}));
  b.onLoad({filter:/.*/,namespace:'view'},()=>({contents:'import React from "react"; export default function View({tasks}){return <section aria-label="Visible tasks">{tasks.map(t=><p key={t.id}>{t.title}</p>)}</section>}',loader:'jsx'}));
  b.onResolve({filter:/AssignedTaskFocus|NewTaskModal|\/ui\/Avatar$/},args=>({path:args.path,namespace:'stub'}));
  b.onLoad({filter:/.*/,namespace:'stub'},()=>({contents:'export default function Stub(){return null;}'}));
 }}]});
 const mod=new Module(path.resolve('tests/Frontend/task-department-bundle.cjs'));mod.filename=mod.id;mod.paths=Module._nodeModulePaths(process.cwd());mod._compile(bundle.outputFiles[0].text,mod.filename);
 global.__epTestPage={url:'/admin/tasks',props:{auth:{user:{id:1,role:'admin'}}}};
 const root=createRoot(document.getElementById('root'));
 const button=name=>[...document.querySelectorAll('button')].find(el=>el.textContent.trim()===name);
 try{
 await act(async()=>root.render(React.createElement(mod.exports.default,{department:'admin',all_tasks:[{id:1,title:'Campaign preparation',department:'marketing'},{id:2,title:'Student follow-up',department:'education'}]})));
 await act(async()=>button('Filters').click());
 const select=[...document.querySelectorAll('select')].find(el=>[...el.options].some(o=>o.textContent==='All departments'));
 assert.ok([...select.options].some(o=>o.value==='marketing'&&o.textContent==='Marketing'));
 await act(async()=>{select.value='marketing';select.dispatchEvent(new Event('change',{bubbles:true}));});
 for(const view of ['Kanban','Calendar','List']){
  await act(async()=>button(view).click());
  assert.match(document.querySelector('[aria-label="Visible tasks"]').textContent,/Campaign preparation/);
  assert.doesNotMatch(document.querySelector('[aria-label="Visible tasks"]').textContent,/Student follow-up/);
 }
 await act(async()=>button('Clear all').click());
 assert.match(document.querySelector('[aria-label="Visible tasks"]').textContent,/Student follow-up/);
 }finally{await act(async()=>root.unmount());}
});
