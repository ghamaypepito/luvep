import { test } from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';

const bundle = await build({
    stdin: {contents: `import React, {act, useState} from 'react';
        import {createRoot} from 'react-dom/client';
        import DailyTaskEditor from './resources/js/components/hr/DailyTaskEditor.jsx';
        window.IS_REACT_ACT_ENVIRONMENT = true; window.act = act;
        const root = createRoot(document.getElementById('root'));
        function Harness({initial, disabled}) { const [tasks, setTasks] = useState(initial);
            window.tasks = tasks;
            return <DailyTaskEditor tasks={tasks} onChange={setTasks} disabled={disabled}/>; }
        window.mount = props => act(() => root.render(<Harness {...props}/>));
        window.unmount = () => act(() => root.unmount());`, resolveDir: process.cwd(), loader:'jsx'},
    bundle:true, write:false, format:'iife', jsx:'automatic',
});
function mount(initial = [], disabled = false) {
    const dom = new JSDOM('<div id="root"></div>', {runScripts:'outside-only', url:'https://hr.test'});
    dom.window.eval(bundle.outputFiles[0].text); dom.window.mount({initial, disabled}); return dom;
}
function click(w, label) {
    const button = [...w.document.querySelectorAll('button')].find(el => el.textContent.trim() === label);
    assert.ok(button, label); w.act(() => button.click());
}
function type(w, input, value) {
    w.act(() => {
        const prototype = input.tagName === 'TEXTAREA' ? w.HTMLTextAreaElement.prototype : w.HTMLInputElement.prototype;
        Object.getOwnPropertyDescriptor(prototype, 'value').set.call(input, value);
        input.dispatchEvent(new w.Event('input', {bubbles:true}));
    });
}
test('adds focused tasks and editable checkable subtasks and removes only the chosen item', () => {
    const dom = mount(); const w = dom.window;
    try {
        click(w, 'Add task');
        const task = w.document.querySelector('textarea');
        assert.equal(w.document.activeElement, task);
        type(w, task, 'Client application');
        click(w, 'Add subtask');
        const subtask = w.document.querySelector('[aria-label="Subtask 1 for task 1"]');
        assert.equal(w.document.activeElement, subtask);
        type(w, subtask, 'Request passport');
        const checkbox = w.document.querySelector('input[type="checkbox"]');
        w.act(() => checkbox.click());
        assert.equal(w.tasks[0].task, 'Client application');
        assert.equal(w.tasks[0].subtasks[0].title, 'Request passport');
        assert.equal(w.tasks[0].subtasks[0].completed, true);
        click(w, 'Remove subtask 1');
        assert.equal(w.tasks[0].subtasks.length, 0);
        click(w, 'Remove task 1');
        assert.equal(w.tasks.length, 0);
    } finally {w.unmount(); w.close();}
});
test('retains task metadata and timing when editing and respects disabled history', () => {
    const original = {task:'Plan', status:'todo', category:'client', reference:'Client A', start:'08:00', end:'09:00', origin_date:'2026-12-01', seconds:3600, subtasks:[{title:'Call', completed:false}]};
    const dom = mount([original]); const w = dom.window;
    try {
        type(w, w.document.querySelector('textarea'), 'Updated plan');
        assert.equal(w.tasks[0].origin_date, '2026-12-01');
        assert.equal(w.tasks[0].start, '08:00');
        assert.equal(w.tasks[0].seconds, 3600);
        assert.equal(w.tasks[0].subtasks[0].title, 'Call');
    } finally {w.unmount(); w.close();}
    const frozen = mount([original], true);
    try {
        click(frozen.window, 'Add task');
        click(frozen.window, 'Add subtask');
        assert.equal(frozen.window.tasks.length, 1);
        assert.equal(frozen.window.tasks[0].subtasks.length, 1);
        assert.ok(frozen.window.document.querySelector('fieldset').disabled);
    } finally {frozen.window.unmount(); frozen.window.close();}
});

test('adding unfinished work reopens a done parent and never marks the parent done automatically', () => {
    const dom = mount([{task:'Finished', status:'done', subtasks:[]}]); const w = dom.window;
    try {
        click(w, 'Add subtask');
        assert.equal(w.tasks[0].status, 'todo');
        assert.equal(w.document.querySelector('option[value="done"]').disabled, true);
        w.act(() => w.document.querySelector('input[type="checkbox"]').click());
        assert.equal(w.tasks[0].status, 'todo');
        assert.equal(w.document.querySelector('option[value="done"]').disabled, false);
    } finally {w.unmount(); w.close();}
});
