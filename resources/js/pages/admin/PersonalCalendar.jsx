import { Head, Link, useForm } from "@inertiajs/react";
import { ChevronLeft, ChevronRight, Plus } from "lucide-react";
import { useState } from "react";

const calendarUrl = "/admin/my-task-calendar";
const weekdays = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"];
const inputClass = "w-full rounded-lg border border-gray-300 px-3 py-2 text-sm";
const dateLabel = (date, options) =>
    new Intl.DateTimeFormat("en-NZ", { ...options, timeZone: "UTC" }).format(new Date(date + "T00:00:00Z"));
const monthKey = (date) => date.toISOString().slice(0, 7);

function TaskForm({ task, selectedDay, onClose }) {
    const form = useForm({ title: task?.title ?? "", due_on: task?.due_on ?? selectedDay });

    function save(event) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => onClose(form.data.due_on) };
        if (task) {
            form.patch(`${calendarUrl}/${task.id}`, options);
        } else {
            form.post(calendarUrl, options);
        }
    }

    return (
        <form onSubmit={save} className="mt-4 space-y-3 rounded-xl border border-gray-200 bg-gray-50 p-4">
            <h3 className="font-semibold">{task ? "Edit task" : "New task"}</h3>
            <label className="block space-y-1 text-sm">
                <span>Task</span>
                <input required maxLength={200} className={inputClass} value={form.data.title} onChange={(e) => form.setData("title", e.target.value)} />
                {form.errors.title && <span role="alert" className="text-red-700">{form.errors.title}</span>}
            </label>
            <label className="block space-y-1 text-sm">
                <span>Due date</span>
                <input required type="date" className={inputClass} value={form.data.due_on} onChange={(e) => form.setData("due_on", e.target.value)} />
                {form.errors.due_on && <span role="alert" className="text-red-700">{form.errors.due_on}</span>}
            </label>
            <div className="flex items-center gap-3">
                <button disabled={form.processing} className="rounded-lg bg-gray-900 px-3 py-2 text-sm font-semibold text-white disabled:opacity-50">Save task</button>
                <button disabled={form.processing} type="button" onClick={() => onClose()} className="rounded-lg px-3 py-2 text-sm text-gray-700">Cancel</button>
            </div>
        </form>
    );
}

function GoogleReminderForm({ task }) {
    const form = useForm({ time: "09:00", minutes: 10 });

    return (
        <form className="mt-3 space-y-2" onSubmit={event => {
            event.preventDefault();
            form.post(`${calendarUrl}/${task.id}/google-reminder`, { preserveScroll: true });
        }}>
            <div className="flex flex-wrap items-end gap-2">
                <label className="block text-xs">Time (NZ)
                    <input className={inputClass} required type="time" value={form.data.time}
                        onChange={event => form.setData("time", event.target.value)} />
                </label>
                <label className="block text-xs">Notify
                    <select className={inputClass} value={form.data.minutes}
                        onChange={event => form.setData("minutes", Number(event.target.value))}>
                        <option value={0}>At the event time</option>
                        <option value={5}>5 minutes before</option>
                        <option value={10}>10 minutes before</option>
                        <option value={30}>30 minutes before</option>
                        <option value={60}>1 hour before</option>
                    </select>
                </label>
                <button type="submit" disabled={form.processing}
                    className="rounded-lg bg-gray-900 px-3 py-2 text-sm font-semibold text-white disabled:opacity-50">
                    Save Google reminder
                </button>
            </div>
            <p className="text-xs text-gray-600">Save the reminder again after changing the task’s date or title. Manage saved reminders in Google Calendar.</p>
            {Object.values(form.errors).map(message => <p key={message} role="alert" className="text-xs text-red-700">{message}</p>)}
        </form>
    );
}

function TaskRow({ task, today, onEdit, googleConnected }) {
    const form = useForm({ completed: !task.completed_at });
    const [reminderOpen, setReminderOpen] = useState(false);
    const overdue = !task.completed_at && task.due_on < today;

    function toggleCompleted() {
        form.transform(() => ({ completed: !task.completed_at }));
        form.patch(`${calendarUrl}/${task.id}`, { preserveScroll: true });
    }

    return (
        <li className="flex items-start gap-3 border-b border-gray-100 py-3 last:border-b-0">
            <input
                type="checkbox"
                aria-label={`${task.completed_at ? "Reopen" : "Complete"} ${task.title}`}
                checked={Boolean(task.completed_at)}
                disabled={form.processing}
                onChange={toggleCompleted}
                className="mt-1 rounded border-gray-300"
            />
            <div className="min-w-0 flex-1">
                <p className={`break-words text-sm ${task.completed_at ? "text-gray-500 line-through" : "font-medium text-gray-900"}`}>{task.title}</p>
                {overdue && <p className="mt-1 text-xs font-medium text-red-700">Overdue · {dateLabel(task.due_on, { day: "numeric", month: "short", year: "numeric" })}</p>}
                {googleConnected && !task.completed_at && (
                    <div className="mt-1">
                        <button type="button" aria-expanded={reminderOpen} onClick={() => setReminderOpen(!reminderOpen)}
                            className="text-xs font-medium text-gray-700 hover:underline">Google reminder</button>
                        {reminderOpen && <GoogleReminderForm task={task} />}
                    </div>
                )}
            </div>
            <button type="button" onClick={() => onEdit(task)} className="text-sm font-medium text-gray-700 hover:underline">Edit</button>
        </li>
    );
}

export default function PersonalCalendar({ month, today, day: openedDay, tasks, agenda, googleCalendar = {} }) {
    const [selected, setSelected] = useState(openedDay ?? today);
    const [editor, setEditor] = useState(null);
    const disconnect = useForm({});
    const first = month + "-01";
    const date = new Date(first + "T00:00:00Z");
    const year = date.getUTCFullYear();
    const monthIndex = date.getUTCMonth();
    const previous = monthKey(new Date(Date.UTC(year, monthIndex - 1, 1)));
    const next = monthKey(new Date(Date.UTC(year, monthIndex + 1, 1)));
    const offset = (date.getUTCDay() + 6) % 7;
    const days = new Date(Date.UTC(year, monthIndex + 1, 0)).getUTCDate();
    const selectedDay = selected.startsWith(month + "-") ? selected : today.startsWith(month + "-") ? today : first;
    const tasksByDay = new Map();
    for (const task of tasks) {
        const dayTasks = tasksByDay.get(task.due_on) ?? [];
        dayTasks.push(task);
        tasksByDay.set(task.due_on, dayTasks);
    }
    const rows = selectedDay === today
        ? [...(tasksByDay.get(today) ?? []), ...agenda.filter((task) => task.due_on < today)]
        : tasksByDay.get(selectedDay) ?? [];

    return (
        <main className="mx-auto max-w-7xl p-4 sm:p-6">
            <Head title="My Task Calendar" />
            <section aria-label="Google Calendar" className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-gray-200 bg-white p-4">
                <div>
                    <h2 className="font-semibold">Google Calendar</h2>
                    <p className="mt-1 text-sm text-gray-600">{googleCalendar.connected
                        ? "Connected. Save a Google reminder from a task, and enable Google Calendar notifications on your phone."
                        : googleCalendar.available ? "Connect your Google account to save reminders for selected tasks."
                            : "Google Calendar connection is unavailable in this environment."}</p>
                </div>
                {googleCalendar.connected ? <button type="button" disabled={disconnect.processing}
                    className="rounded-lg border border-gray-200 px-3 py-2 text-sm font-medium"
                    onClick={() => disconnect.delete(`${calendarUrl}/google`, { preserveScroll: true })}>Disconnect</button>
                    : googleCalendar.available && <a href={`${calendarUrl}/google/connect`}
                        className="rounded-lg border border-gray-200 px-3 py-2 text-sm font-medium">Connect Google Calendar</a>}
            </section>
            <div className="grid gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
                <section aria-label="Calendar" className="rounded-2xl border border-gray-200 bg-white p-3 sm:p-5">
                    <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
                        <h2 className="font-semibold">{dateLabel(first, { month: "long", year: "numeric" })}</h2>
                        <div className="flex items-center gap-1">
                            <Link href={`${calendarUrl}?month=${previous}`} aria-label="Previous month" className="rounded-lg p-2 hover:bg-gray-100"><ChevronLeft size={18} /></Link>
                            <Link href={calendarUrl} onClick={() => { setSelected(today); setEditor(null); }} className="rounded-lg px-3 py-2 text-sm hover:bg-gray-100">Today</Link>
                            <Link href={`${calendarUrl}?month=${next}`} aria-label="Next month" className="rounded-lg p-2 hover:bg-gray-100"><ChevronRight size={18} /></Link>
                        </div>
                    </div>
                    <div className="grid grid-cols-7 gap-1">
                        {weekdays.map((day) => <span key={day} className="py-2 text-center text-xs font-medium text-gray-600">{day}</span>)}
                        {Array.from({ length: offset }, (_, i) => <div key={`empty-${i}`} />)}
                        {Array.from({ length: days }, (_, i) => {
                            const day = `${month}-${String(i + 1).padStart(2, "0")}`;
                            const count = (tasksByDay.get(day) ?? []).filter((task) => !task.completed_at).length;
                            return (
                                <button type="button" key={day} aria-label={`${dateLabel(day, { day: "numeric", month: "long" })}, ${count} open ${count === 1 ? "task" : "tasks"}`}
                                    aria-pressed={day === selectedDay} aria-current={day === today ? "date" : undefined}
                                    onClick={() => { setSelected(day); setEditor(null); }}
                                    className={`min-h-12 rounded-lg border px-1 py-2 text-sm sm:min-h-16 ${day === selectedDay ? "border-gray-900 bg-gray-900 text-white" : "border-gray-100 bg-gray-50 text-gray-900 hover:border-gray-300"}`}>
                                    <span>{i + 1}</span>
                                    {count > 0 && <span className="block text-xs">{count}<span className="hidden sm:inline"> open</span></span>}
                                </button>
                            );
                        })}
                    </div>
                </section>
                <section aria-label="Task list" className="rounded-2xl border border-gray-200 bg-white p-4 sm:p-5">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h2 className="font-semibold">{selectedDay === today ? "Today’s tasks" : dateLabel(selectedDay, { weekday: "long", day: "numeric", month: "long" })}</h2>
                        <button type="button" onClick={() => setEditor({ task: null })} className="inline-flex items-center gap-1 rounded-lg border border-gray-200 px-3 py-2 text-sm font-medium"><Plus size={16} /> Add task</button>
                    </div>
                    {editor && <TaskForm key={editor.task?.id ?? selectedDay} task={editor.task} selectedDay={selectedDay}
                        onClose={(day) => { if (day) setSelected(day); setEditor(null); }} />}
                    {rows.length > 0 ? (
                        <ul className="mt-2">
                            {rows.map((task) => <TaskRow key={task.id} task={task} today={today} onEdit={(value) => setEditor({ task: value })}
                                googleConnected={googleCalendar.available && googleCalendar.connected} />)}
                        </ul>
                    ) : <p className="mt-4 text-sm text-gray-600">No tasks for this day.</p>}
                </section>
            </div>
        </main>
    );
}
