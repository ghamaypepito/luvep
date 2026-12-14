import { useLayoutEffect, useRef } from 'react';

/** Personal DTR tasks. The report form owns persistence and optimistic versions. */
export default function DailyTaskEditor({ tasks = [], onChange, disabled = false }) {
    const fields = useRef(null);
    const nextFocus = useRef(null);
    useLayoutEffect(() => {
        if (nextFocus.current) {
            fields.current?.querySelector(nextFocus.current)?.focus();
            nextFocus.current = null;
        }
    }, [tasks]);
    const updateTask = (index, changes) => {
        if (!disabled) onChange(tasks.map((task, i) => i === index ? { ...task, ...changes } : task));
    };
    const addTask = () => {
        if (disabled || tasks.length >= 200) return;
        nextFocus.current = `[data-task-title="${tasks.length}"]`;
        onChange([...tasks, { task: '', start: '', end: '', category: 'other', reference: '', status: 'todo', subtasks: [] }]);
    };
    const addSubtask = (index) => {
        const subtasks = tasks[index].subtasks || [];
        if (disabled || subtasks.length >= 50) return;
        nextFocus.current = `[data-subtask-title="${index}-${subtasks.length}"]`;
        updateTask(index, {
            subtasks: [...subtasks, { title: '', completed: false }],
            ...(tasks[index].status === 'done' ? { status: 'todo' } : {}),
        });
    };
    const updateSubtask = (index, childIndex, changes) => {
        const task = tasks[index];
        updateTask(index, {
            subtasks: (task.subtasks || []).map((child, i) => i === childIndex ? { ...child, ...changes } : child),
            ...(changes.completed === false && task.status === 'done' ? { status: 'todo' } : {}),
        });
    };
    return (
        <fieldset ref={fields} disabled={disabled}>
            <legend>Tasks</legend>
            <button type="button" className="hr-button-secondary" disabled={disabled || tasks.length >= 200} onClick={addTask}>Add task</button>
            {tasks.length === 0 && <p>Add your personal tasks for this workday.</p>}
            {tasks.map((task, index) => {
                const subtasks = task.subtasks || [];
                const unfinished = subtasks.some(child => !child.completed);
                return (
                    <div className="hr-task-editor" key={index}>
                        <label>
                            Task {index + 1}
                            <textarea data-task-title={index} value={task.task || task.description || ''} maxLength={2000} onChange={e => updateTask(index, { task: e.target.value })} />
                        </label>
                        {task.origin_date && <small>Carried from {task.origin_date}</small>}
                        <div className="hr-field-grid">
                            {['start', 'end'].map(key => <label key={key}>
                                {key === 'start' ? 'Started' : 'Finished'}
                                <input type="time" step="1" value={task[key] || ''} onChange={e => updateTask(index, { [key]: e.target.value })} />
                            </label>)}
                            <label>Category
                                <select value={task.category || 'other'} onChange={e => updateTask(index, { category: e.target.value })}>
                                    {['client', 'admin', 'meeting', 'training', 'other'].map(value => <option key={value}>{value}</option>)}
                                </select>
                            </label>
                            <label>Status
                                <select value={task.status || 'todo'} onChange={e => updateTask(index, { status: e.target.value })}>
                                    {['todo', ...(task.status === 'carry' ? ['carry'] : []), 'in_progress', 'done', 'carried_over'].map(value => <option key={value} value={value} disabled={value === 'done' && unfinished}>{value.replaceAll('_', ' ')}</option>)}
                                </select>
                            </label>
                        </div>
                        <label>Client or reference
                            <input value={task.reference || ''} maxLength={250} onChange={e => updateTask(index, { reference: e.target.value })} />
                        </label>
                        <div role="group" aria-label={`Subtasks for task ${index + 1}`}>
                            {subtasks.map((child, childIndex) => <div className="hr-task-editor" key={childIndex}>
                                <label style={{ display: 'flex', alignItems: 'center', gap: '0.5rem' }}>
                                    <input type="checkbox" style={{ width: 'auto' }} aria-label={`Complete subtask ${childIndex + 1} for task ${index + 1}`} checked={Boolean(child.completed)} onChange={e => updateSubtask(index, childIndex, { completed: e.target.checked })} />
                                    <span>Subtask {childIndex + 1}</span>
                                </label>
                                <input data-subtask-title={`${index}-${childIndex}`} aria-label={`Subtask ${childIndex + 1} for task ${index + 1}`} value={child.title} maxLength={500} onChange={e => updateSubtask(index, childIndex, { title: e.target.value })} />
                                <button type="button" className="hr-button-secondary" onClick={() => updateTask(index, { subtasks: subtasks.filter((_, i) => i !== childIndex) })}>Remove subtask {childIndex + 1}</button>
                            </div>)}
                            <button type="button" className="hr-button-secondary" disabled={disabled || subtasks.length >= 50} onClick={() => addSubtask(index)}>Add subtask</button>
                        </div>
                        {unfinished && <small>Complete all subtasks before marking this task done.</small>}
                        <button type="button" className="hr-button-secondary" onClick={() => !disabled && onChange(tasks.filter((_, i) => i !== index))}>Remove task {index + 1}</button>
                    </div>
                );
            })}
        </fieldset>
    );
}
