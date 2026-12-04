import { useState } from 'react';
import axios from 'axios';
import MediaDialog from './MediaDialog';
import { API, mediaError, useContents } from './mediaApi';

function FileActionDialog({ title, description, onClose, onSave, label, ready, children }) {
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');

    async function submit(event) {
        event.preventDefault();
        if (saving || !ready) return;
        setSaving(true);
        setError('');
        try {
            await onSave();
        } catch (error) {
            setError(mediaError(error));
        } finally {
            setSaving(false);
        }
    }

    return <MediaDialog title={title} description={description} onClose={onClose} busy={saving}>
        <form className="md-folder-form" onSubmit={submit}>
            {children}
            {error && <p role="alert" className="md-error">{error}</p>}
            <footer className="md-dialog-actions">
                <button type="button" className="md-secondary" onClick={onClose} disabled={saving}>Cancel</button>
                <button type="submit" className="md-primary" disabled={saving || !ready}>{saving ? 'Saving…' : label}</button>
            </footer>
        </form>
    </MediaDialog>;
}

export function MoveFilesDialog({ folder, files, onClose, onSaved }) {
    const [destination, setDestination] = useState('');
    const { data, loading, error, reload } = useContents({}, `${API}/folders/${folder.id}/destinations`);
    const options = (data?.folders ?? []).filter(option => files.some(file => file.folder_id !== option.id));

    async function save() {
        const { data } = await axios.patch(`${API}/folders/${destination}/files/move`, { file_ids: files.map(file => file.id) });
        onSaved(data.moved);
    }

    return <FileActionDialog title="Move selected files" description="Choose a destination in this client’s folder with the same sharing access."
        onClose={onClose} onSave={save} label="Move files" ready={!loading && !error && options.some(option => String(option.id) === destination)}>
        {loading ? <p role="status">Loading destinations…</p> : error ? <p role="alert" className="md-error">{mediaError(error)} <button type="button" onClick={reload}>Retry</button></p> :
            <label>Destination folder
                <select required value={destination} onChange={event => setDestination(event.target.value)}>
                    <option value="">Choose a folder</option>
                    {options.map(option => <option key={option.id} value={option.id}>{option.path}</option>)}
                </select>
            </label>}
        {!loading && !error && options.length === 0 && <p>Create a subfolder before moving files.</p>}
    </FileActionDialog>;
}

export function RenameFileDialog({ file, onClose, onSaved }) {
    const [name, setName] = useState(file.name);

    async function save() {
        await axios.patch(`${API}/files/${file.id}`, { name: name.trim() });
        onSaved();
    }

    return <FileActionDialog title="Rename file" description="Keep the existing file extension." onClose={onClose}
        onSave={save} label="Save name" ready={Boolean(name.trim()) && name.trim() !== file.name}>
        <label>File name<input required maxLength={255} value={name} onChange={event => setName(event.target.value)}/></label>
    </FileActionDialog>;
}
