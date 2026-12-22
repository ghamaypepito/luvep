import {crmParams} from './crm-location'
import React from 'react'

const placeholderRows = Array.from({ length: 6 }, (_, index) => index)

export function ActivitySkeleton({ variant = 'activity' }) {
    return <div className={'crm-loading-lines crm-loading-' + variant} role="status">
        <span className="crm-skeleton-label">{variant === 'messages' ? 'Loading messages' : 'Loading email history'}</span>
        <div aria-hidden="true">
            <div className="crm-shimmer"/><div className="crm-shimmer"/><div className="crm-shimmer"/>
        </div>
    </div>
}

export function CrmStartupSkeleton() {
    const page = crmParams().get('page')
    const showInbox = !page || page === 'inbox'
    return <main className={'crm-loading-screen' + (showInbox ? ' crm-loading-inbox' : '')} role="status">
        <span className="crm-skeleton-label">Loading Luvep CRM</span>
        <div className="crm-loading-sidebar" aria-hidden="true">
            <div className="crm-shimmer"/>
            {placeholderRows.map(index => <div key={index} className="crm-shimmer"/>)}
        </div>
        <div className="crm-loading-toolbar" aria-hidden="true"><div className="crm-shimmer"/></div>
        <div className="crm-loading-content" aria-hidden="true">
            <div className="crm-shimmer crm-loading-heading"/>
            <div className="crm-loading-card">
                {placeholderRows.map(index => <div className="crm-loading-row" key={index}>
                    <div className="crm-shimmer"/><div className="crm-shimmer"/><div className="crm-shimmer"/>
                </div>)}
            </div>
        </div>
        {showInbox && <div className="crm-loading-conversation" aria-hidden="true">
            <div className="crm-shimmer"/><div className="crm-shimmer"/><div className="crm-shimmer"/>
        </div>}
    </main>
}
