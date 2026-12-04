import {FileText,FileImage,FileVideo,FileSpreadsheet,Download,Folder,FolderOpen,Check} from 'lucide-react';
import {fileSize,statusLabel} from './mediaApi';
export function FileIcon({file,large=false}){const mime=file.mime||'',Icon=mime.startsWith('image/')?FileImage:mime.startsWith('video/')?FileVideo:/sheet|excel|csv/.test(mime)?FileSpreadsheet:FileText;return <span className={`md-file-icon ${large?'md-file-large':''}`}><Icon size={large?30:20} strokeWidth={1.6}/></span>}
export function Status({status}){return <span className={`md-status ${status==='Approved'?'md-approved':['Submitted','UnderReview','Checked'].includes(status)?'md-pending':status==='Rejected'?'md-rejected':''}`}>{status==='Approved'&&<Check size={11}/>} {statusLabel[status]||status}</span>}
function FolderButton({folder,onOpen}) {
    const count = folder.file_count ?? 0;
    return <button type="button" className="md-file-name md-folder-row" onClick={() => onOpen(folder.id)}>
        <span className="md-file-icon"><Folder size={20} strokeWidth={1.6}/></span>
        <span>{folder.name}</span>
        <small>{count} {count === 1 ? 'document' : 'documents'}</small>
    </button>;
}

export default function FileBrowser({files=[],folders=[],onOpenFolder,selected=[],onToggle,onPreview,layout='list',noteOnly=false,pick=false}){
 const selectable=typeof onToggle==='function';
 const disabled=file=>noteOnly&&(file.size>10*1048576||!['application/pdf','image/jpeg','image/png','image/webp','image/gif','image/heic'].includes(file.mime));
 if(!files.length && !folders.length)return <div className="md-empty"><FolderOpen size={32}/><h3>No files here yet</h3><p>Upload a file or open another folder.</p></div>;
 if(layout==='grid')return <div className="md-file-grid">{folders.map(folder => <article key={`folder-${folder.id}`}><FolderButton folder={folder} onOpen={onOpenFolder}/></article>)}{files.map(file=><article key={file.id} className={selected.includes(file.id)?'md-selected':''}><div className="md-grid-art">{file.mime?.startsWith('image/')&&file.size<10*1048576?<img src={file.preview_url} alt={file.name} loading="lazy"/>:<FileIcon file={file} large/>}{selectable&&<input type="checkbox" aria-label={`Select ${file.name}`} checked={selected.includes(file.id)} disabled={disabled(file)} onChange={()=>onToggle(file)}/>}</div><button type="button" className="md-file-name" onClick={()=>pick?onToggle(file):onPreview?.(file)} disabled={pick&&disabled(file)}>{file.name}</button><Status status={file.status}/><div className="md-grid-foot"><span>{fileSize(file.size)}</span><a href={file.download_url} aria-label={`Download ${file.name}`}><Download size={16}/></a></div></article>)}</div>;
 return <div className="md-table-scroll"><table className="md-file-table"><thead><tr>{selectable&&<th><span className="sr-only">Select</span></th>}<th>Name</th><th>Added by</th><th>Status</th><th>Size</th><th><span className="sr-only">Download</span></th></tr></thead><tbody>{folders.map(folder => <tr key={`folder-${folder.id}`} className="md-subfolder-row">{selectable && <td/>}<td colSpan={5}><FolderButton folder={folder} onOpen={onOpenFolder}/></td></tr>)}{files.map(file=><tr key={file.id} className={selected.includes(file.id)?'md-selected':''}>{selectable&&<td><input type="checkbox" aria-label={`Select ${file.name}`} checked={selected.includes(file.id)} disabled={disabled(file)} onChange={()=>onToggle(file)}/></td>}<td><button type="button" className="md-file-name" disabled={pick&&disabled(file)} onClick={()=>pick?onToggle(file):onPreview?.(file)}><FileIcon file={file}/><span>{file.name}{disabled(file)&&<small>Notes accept PDF/images up to 10 MB</small>}</span></button></td><td>{file.added_by||'EP team'}</td><td><Status status={file.status}/></td><td className="md-nowrap">{fileSize(file.size)}</td><td><a className="md-icon" href={file.download_url} aria-label={`Download ${file.name}`}><Download size={16}/></a></td></tr>)}</tbody></table></div>;
}
