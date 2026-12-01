import React, { useMemo, useState } from 'react';
import { RefreshCw, Search } from 'lucide-react';
import type { ActivityLog } from '../../lib/types';
import GlassCard from './GlassCard';
import Button from './Button';

interface ActivityLogsPanelProps {
  logs: ActivityLog[];
  eyebrow: string;
  title: string;
  subtitle: string;
  onRefresh?: () => void | Promise<void>;
  emptyMessage?: string;
}

export const ActivityLogsPanel: React.FC<ActivityLogsPanelProps> = ({
  logs,
  eyebrow,
  title,
  subtitle,
  onRefresh,
  emptyMessage = 'No activity log entries recorded yet.',
}) => {
  const [searchTerm, setSearchTerm] = useState('');
  const [refreshing, setRefreshing] = useState(false);

  const filteredLogs = useMemo(() => {
    const q = searchTerm.trim().toLowerCase();
    if (!q) return logs;
    return logs.filter((log) => {
      const displayTitle = (log.title || log.action || '').toLowerCase();
      const desc = (log.description || '').toLowerCase();
      const userName = (log.user?.name || '').toLowerCase();
      const userRole = (log.user?.role || '').toLowerCase();
      return (
        displayTitle.includes(q) ||
        desc.includes(q) ||
        userName.includes(q) ||
        userRole.includes(q)
      );
    });
  }, [logs, searchTerm]);

  const handleRefresh = async () => {
    if (!onRefresh || refreshing) return;
    setRefreshing(true);
    try {
      await onRefresh();
    } finally {
      setRefreshing(false);
    }
  };

  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: '1.25rem' }}>
      <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-end', flexWrap: 'wrap', gap: '1rem' }}>
        <div>
          <span style={{ fontSize: '0.78rem', color: 'var(--primary-300)', letterSpacing: '1px', textTransform: 'uppercase', fontWeight: 600 }}>
            {eyebrow}
          </span>
          <h1 style={{ fontSize: '1.85rem', fontWeight: 800, color: 'white', marginTop: '0.2rem', marginBottom: '0.25rem' }}>
            {title}
          </h1>
          <p style={{ color: 'var(--neutral-300)', margin: 0, fontSize: '0.9rem' }}>
            {subtitle}
          </p>
        </div>

        <div style={{ display: 'flex', alignItems: 'center', gap: '0.6rem', flexWrap: 'wrap' }}>
          <div style={{ position: 'relative', minWidth: '240px' }}>
            <Search
              size={14}
              style={{
                position: 'absolute',
                left: '0.75rem',
                top: '50%',
                transform: 'translateY(-50%)',
                color: 'var(--neutral-400)',
                pointerEvents: 'none',
              }}
            />
            <input
              type="text"
              value={searchTerm}
              onChange={(e) => setSearchTerm(e.target.value)}
              placeholder="Search title, description, or user..."
              className="form-input"
              aria-label="Search activity logs"
              style={{ paddingLeft: '2.1rem', height: '36px', fontSize: '0.84rem' }}
            />
          </div>

          {onRefresh && (
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={handleRefresh}
              disabled={refreshing}
              isLoading={refreshing}
            >
              <RefreshCw size={14} /> Refresh
            </Button>
          )}
        </div>
      </div>

      <GlassCard style={{ padding: 0, overflow: 'hidden' }}>
        <div className="table-responsive" style={{ margin: 0 }}>
          <table style={{ width: '100%', minWidth: '640px', borderCollapse: 'collapse', textAlign: 'left', color: 'white', fontSize: '0.85rem' }}>
            <thead>
              <tr style={{ background: 'rgba(255,255,255,0.06)', borderBottom: '1px solid var(--glass-border)' }}>
                <th style={{ padding: '0.8rem 1rem' }}>Title</th>
                <th style={{ padding: '0.8rem 1rem' }}>User / Role</th>
                <th style={{ padding: '0.8rem 1rem' }}>Description</th>
                <th style={{ padding: '0.8rem 1rem' }}>Timestamp</th>
              </tr>
            </thead>
            <tbody>
              {filteredLogs.length === 0 ? (
                <tr>
                  <td colSpan={4} style={{ padding: '2rem', textAlign: 'center', color: 'var(--neutral-400)' }}>
                    {searchTerm.trim() ? 'No matching activity logs found.' : emptyMessage}
                  </td>
                </tr>
              ) : (
                filteredLogs.map((log) => {
                  const displayTitle = log.title || log.action;
                  return (
                    <tr key={log.id} style={{ borderBottom: '1px solid rgba(255,255,255,0.04)' }}>
                      <td style={{ padding: '0.8rem 1rem', fontWeight: 600, color: 'var(--primary-300)', whiteSpace: 'nowrap' }}>
                        {displayTitle}
                      </td>
                      <td style={{ padding: '0.8rem 1rem' }}>
                        <div style={{ fontWeight: 500, color: '#f8fafc' }}>
                          {log.user?.name || `User #${log.user_id || 'System'}`}
                        </div>
                        {log.user?.role && (
                          <div style={{ fontSize: '0.72rem', color: 'var(--neutral-400)', textTransform: 'capitalize' }}>
                            {String(log.user.role) === 'principal' ? 'Dean' : log.user.role}
                          </div>
                        )}
                      </td>
                      <td style={{ padding: '0.8rem 1rem', color: 'var(--neutral-200)', lineHeight: 1.45 }}>
                        {log.description || 'User action recorded.'}
                      </td>
                      <td style={{ padding: '0.8rem 1rem', color: 'var(--neutral-400)', whiteSpace: 'nowrap' }}>
                        {new Date(log.created_at).toLocaleString()}
                      </td>
                    </tr>
                  );
                })
              )}
            </tbody>
          </table>
        </div>
      </GlassCard>
    </div>
  );
};
