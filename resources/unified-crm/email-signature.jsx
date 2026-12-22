import React from 'react'

export const luvepLogo = 'https://luvep.com/images/luvep-hr-logo.png'

export function signatureLines(account) {
    return account?.signatureLines ?? (account?.signature ? [{ text: account.signature }] : [])
}

function webUrl(value, protocols) {
    try {
        const url = new URL(value)
        return protocols.includes(url.protocol) ? url.href : ''
    } catch {
        return ''
    }
}

export function EmailSignature({ account }) {
    const logo = webUrl(account?.logoUrl, ['https:'])
    const lines = signatureLines(account).filter(line => line.text?.trim())
    if (!lines.length && !logo) return null
    return <div className="email-signature">
        {lines.map((line, index) => {
            let content = line.text
            if (line.bold) content = <b>{content}</b>
            if (line.italic) content = <i>{content}</i>
            if (line.underline) content = <u>{content}</u>
            const url = webUrl(line.url, ['https:', 'http:'])
            return <div key={index}>{url ? <a href={url} target="_blank" rel="noreferrer">{content}</a> : content}</div>
        })}
        {logo && <img src={logo} alt={account.logoAlt || 'Company logo'} width="96" referrerPolicy="no-referrer"/>}
    </div>
}
