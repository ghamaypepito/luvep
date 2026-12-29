import React, { useState } from 'react'
import { EmailSignature, luvepLogo, signatureLines } from './email-signature'
import { Check, Link2, Mail, UserRound } from 'lucide-react'

const connectionLabels = {
    configured: 'Configured',
    verified: 'Verified',
    not_configured: 'Setup required',
    linked: 'Linked',
    not_linked: 'Not linked',
    no_access: 'No location access',
    unverified: 'Could not verify',
}

function ConnectionStatus({ status }) {
    return <span className="account-connection-status" data-status={status}>{connectionLabels[status]}</span>
}

export function AccountSettings({ account, onSave, onCheckConnection, onLinkAccount, onDisconnectGmail }) {
    const [gmailStatus, setGmailStatus] = useState(() => {
        const result = new URLSearchParams(window.location.search).get('gmail')
        return { connected: 'Gmail connected.', cancelled: 'Gmail connection was cancelled.',
            failed: 'Gmail could not be connected. Check that you allowed both permissions and try again.' }[result] ?? ''
    })
    const [disconnectingGmail, setDisconnectingGmail] = useState(false)

    async function disconnectGmail() {
        setDisconnectingGmail(true)
        try {
            await onDisconnectGmail()
            setGmailStatus('Gmail disconnected.')
        } catch (error) {
            setGmailStatus(error.message)
        } finally {
            setDisconnectingGmail(false)
        }
    }

    const [connectionStatus, setConnectionStatus] = useState(null)
    const [connectionNotice, setConnectionNotice] = useState('')
    const [checking, setChecking] = useState(false)
    const [linking, setLinking] = useState(false)
    const [linkError, setLinkError] = useState(false)

    async function linkAccount() {
        setLinking(true)
        setLinkError(false)
        setConnectionNotice('')
        try {
            await onLinkAccount()
            setConnectionStatus(previous => ({ ...previous, staff: 'verified' }))
            setConnectionNotice('Your existing HighLevel staff account is linked and verified.')
        } catch (error) {
            setLinkError(true)
            setConnectionNotice(error.message)
        } finally {
            setLinking(false)
        }
    }

    async function checkConnection() {
        setChecking(true)
        setLinkError(false)
        setConnectionNotice('')
        try {
            setConnectionStatus(await onCheckConnection())
            setConnectionNotice('Connection check complete.')
        } catch (error) {
            setConnectionStatus(null)
            setConnectionNotice(error.message)
        } finally {
            setChecking(false)
        }
    }

    const [lines, setLines] = useState(() => {
        const saved = signatureLines(account)
        return saved.length ? saved : [{ text: '' }]
    })
    const [logoUrl, setLogoUrl] = useState(account.logoUrl)
    const [logoAlt, setLogoAlt] = useState(account.logoAlt)
    const changeLine = (index, patch) => setLines(current =>
        current.map((line, row) => row === index ? { ...line, ...patch } : line))
    const hasSignature = lines.some(line => line.text.trim()) || logoUrl
    const [newMail, setNewMail] = useState(account.newMail)
    const [replies, setReplies] = useState(account.replies)
    const [busy, setBusy] = useState(false)
    const [notice, setNotice] = useState('')
    const [error, setError] = useState('')
    async function save(event) {
        event.preventDefault()
        if (busy) return
        setBusy(true)
        setError('')
        try {
            await onSave({signatureLines: lines, logoUrl, logoAlt, newMail, replies})
            setNotice('Saved to your account')
        } catch (err) { setError(err.message) }
        finally { setBusy(false) }
    }
    return <div className="account-page">
        <div className="account-panel">
            <h1>Account settings</h1>
            <p>Manage how your emails look across all Luvep portals.</p>
            <section className="account-connections" aria-labelledby="account-connections-title">
                <header>
                    <h2 id="account-connections-title"><Link2/> GoHighLevel connection</h2>
                    <button type="button" onClick={checkConnection} disabled={checking || linking}>
                        {checking ? 'Checking…' : 'Check connection'}
                    </button>
                </header>
                <div className="account-connection-row">
                    <span className="account-connection-icon"><Mail/></span>
                    <div><b>{account.staffSender ? 'Your default business email' : 'Workspace email'}</b><p>{account.sender || 'No business sender configured'}</p></div>
                    <ConnectionStatus status={connectionStatus?.workspace ?? (account.emailConfigured ? 'configured' : 'not_configured')}/>
                </div>
                <div className="account-connection-row">
                    <span className="account-connection-icon"><UserRound/></span>
                    <div><b>Your HighLevel staff account</b><p>{account.name}</p>
                        <p>{account.staffEmail}</p>
                        {!account.staffLinked && <>
                            <p>Use your existing HighLevel staff account with this email.</p>
                            <button type="button" className="link-highlevel-button" disabled={checking || linking} onClick={linkAccount}>
                                <Link2 size={16}/>{linking ? 'Verifying account…' : 'Link HighLevel account'}
                            </button>
                        </>}
                    </div>
                    <ConnectionStatus status={connectionStatus?.staff ?? (account.staffLinked ? 'linked' : 'not_linked')}/>
                </div>
                {connectionNotice && <p className="account-connection-notice" role={linkError ? 'alert' : 'status'}>{connectionNotice}</p>}
            </section>
            <section className="account-connections" aria-labelledby="gmail-connection-title">
                <header><h2 id="gmail-connection-title"><Mail/> Gmail connection</h2></header>
                <div className="account-connection-row">
                    <span className="account-connection-icon"><Mail/></span>
                    <div>
                        <b>Your Gmail sender</b>
                        <p>{account.gmailAddress || 'Send from Gmail and show replies to CRM-tracked threads in contact Activity.'}</p>
                        {account.gmailAddress
                            ? <button type="button" className="link-highlevel-button" disabled={disconnectingGmail} onClick={disconnectGmail}>
                                {disconnectingGmail ? 'Disconnecting…' : 'Disconnect Gmail'}
                            </button>
                            : account.gmailConfigured
                                ? <a className="link-highlevel-button" href="/portal/unified-crm/gmail/connect">Connect Gmail</a>
                                : <><button type="button" className="link-highlevel-button" disabled>Connect Gmail</button>
                                    <p>Gmail OAuth setup is required for this site.</p></>}
                    </div>
                    <ConnectionStatus status={account.gmailAddress ? 'linked' : 'not_linked'}/>
                </div>
                {gmailStatus && <p className="account-connection-notice" role="status">{gmailStatus}</p>}
            </section>
            <form onSubmit={save} onChange={() => { setNotice(''); setError('') }}>
                <fieldset disabled={busy}>
                    <h2>Email signature</h2>
                    <p>Style each line and optionally turn it into a link.</p>
                    <div className="signature-lines">
                        {lines.map((line, index) => <div key={index} className="signature-line" role="group" aria-label={'Signature line ' + (index + 1)}>
                            <label htmlFor={'signature-line-' + index}>Line {index + 1}</label>
                            <textarea id={'signature-line-' + index} rows={line.text.includes('\n') ? 3 : 1}
                                value={line.text} maxLength={1500} onChange={e => changeLine(index, { text: e.target.value })}/>
                            <div className="signature-tools">
                                {['Bold', 'Italic', 'Underline'].map(style => {
                                    const key = style.toLowerCase()
                                    return <button key={key} type="button" aria-pressed={!!line[key]}
                                        onClick={() => changeLine(index, { [key]: !line[key] })}>{style}</button>
                                })}
                                <button type="button" aria-pressed={line.url != null}
                                    onClick={() => changeLine(index, { url: line.url == null ? '' : null })}>Link</button>
                                <button type="button" onClick={() => setLines(current => current.filter((_, row) => row !== index))}>Remove</button>
                            </div>
                            {line.url != null && <label className="signature-url">Link URL<input type="url" value={line.url}
                                placeholder="https://example.com" onChange={e => changeLine(index, { url: e.target.value })}/></label>}
                        </div>)}
                        <button type="button" disabled={lines.length >= 12} onClick={() => setLines(current => [...current, { text: '' }])}>Add line</button>
                    </div>
                    <div className="signature-logo">
                        <label htmlFor="signature-logo">Logo URL</label>
                        <input id="signature-logo" type="url" value={logoUrl} placeholder="https://example.com/logo.png" onChange={e => setLogoUrl(e.target.value)}/>
                        <button type="button" onClick={() => { setLogoUrl(luvepLogo); setLogoAlt('Luvep') }}>Use Luvep logo</button>
                        {logoUrl && <label className="signature-url">Logo description<input required value={logoAlt} maxLength={100} onChange={e => setLogoAlt(e.target.value)}/></label>}
                        <p>Use a public HTTPS image. Some email clients hide images until the recipient chooses to load them.</p>
                    </div>
                    <label><input type="checkbox" checked={newMail} onChange={e => setNewMail(e.target.checked)}/>Include in new emails</label>
                    <label><input type="checkbox" checked={replies} onChange={e => setReplies(e.target.checked)}/>Include in replies and forwards</label>
                </fieldset>
                <div className="account-preview">
                    <h2>Live preview</h2>
                    <div className="preview-mail">
                        <div>From <b>{account.sender || account.name}</b></div>
                        <p>Hi there,</p>
                        <p>Thanks for getting in touch. I’ll follow up with the next steps.</p>
                        <div className="signature-preview">{hasSignature ? <EmailSignature account={{signatureLines: lines, logoUrl, logoAlt}}/> : 'No signature added'}</div>
                    </div>
                </div>
                <div className="account-footer">
                    {error && <p role="alert">{error}</p>}
                    {notice && <span role="status"><Check/>{notice}</span>}
                    <button type="submit" className="primary" disabled={busy}>{busy ? 'Saving…' : 'Save changes'}</button>
                </div>
            </form>
        </div>
    </div>
}
