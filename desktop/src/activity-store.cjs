const crypto = require('node:crypto');
const { DatabaseSync } = require('node:sqlite');

const CONTINUITY_CHECKPOINT_REASONS = new Set([
  'authorization_renewal_checkpoint',
  'authorization_renewed',
  'classification_changed',
  'heartbeat_checkpoint',
  'segment_limit',
  'synchronization_checkpoint',
]);

class ActivityStore {
  constructor(filePath) {
    this.database = new DatabaseSync(filePath);
    this.database.exec(`
      PRAGMA journal_mode = WAL;
      PRAGMA synchronous = FULL;
      PRAGMA busy_timeout = 3000;
      PRAGMA wal_autocheckpoint = 1000;
      CREATE TABLE IF NOT EXISTS activity_intervals (
        id INTEGER PRIMARY KEY,
        sync_id TEXT NOT NULL UNIQUE,
        session_ref TEXT NOT NULL,
        server_session_id TEXT,
        work_mode_interval_id TEXT,
        offline_lease_id TEXT,
        offline_lease_json TEXT,
        offline_lease_expires_at_utc TEXT,
        state TEXT NOT NULL CHECK (state IN ('active', 'idle')),
        connectivity_state TEXT NOT NULL DEFAULT 'unknown' CHECK (connectivity_state IN ('connected', 'offline', 'unknown')),
        started_at_utc TEXT NOT NULL,
        last_sampled_at_utc TEXT NOT NULL,
        ended_at_utc TEXT,
        duration_seconds INTEGER,
        end_reason TEXT,
        sync_state TEXT NOT NULL DEFAULT 'pending' CHECK (sync_state IN ('pending', 'synced')),
        sync_rejection TEXT,
        CHECK (ended_at_utc IS NULL OR ended_at_utc >= started_at_utc),
        CHECK ((ended_at_utc IS NULL AND duration_seconds IS NULL AND end_reason IS NULL)
          OR (ended_at_utc IS NOT NULL AND duration_seconds IS NOT NULL AND end_reason IS NOT NULL))
      );
      CREATE UNIQUE INDEX IF NOT EXISTS activity_one_open_interval
        ON activity_intervals(session_ref) WHERE ended_at_utc IS NULL;
      CREATE INDEX IF NOT EXISTS activity_pending_sync
        ON activity_intervals(sync_state, id);
    `);
    this.ensureColumn('server_session_id', 'TEXT');
    this.ensureColumn('work_mode_interval_id', 'TEXT');
    this.ensureColumn('offline_lease_id', 'TEXT');
    this.ensureColumn('offline_lease_json', 'TEXT');
    this.ensureColumn('offline_lease_expires_at_utc', 'TEXT');
    this.ensureColumn('connectivity_state', "TEXT NOT NULL DEFAULT 'unknown' CHECK (connectivity_state IN ('connected', 'offline', 'unknown'))");
    this.ensureColumn('sync_rejection', 'TEXT');
    this.database.exec(`CREATE INDEX IF NOT EXISTS activity_pending_lease ON activity_intervals(sync_state, offline_lease_id, id);`);
    this.recoverOpenIntervals();
  }

  ensureColumn(name, type) {
    const columns = this.database.prepare('PRAGMA table_info(activity_intervals)').all();
    if (!columns.some((column) => column.name === name)) {
      this.database.exec(`ALTER TABLE activity_intervals ADD COLUMN ${name} ${type}`);
    }
  }

  start({ sessionRef, state, connectivityState = 'unknown', startedAt, authorization }) {
    const insert = this.database.prepare(`
      INSERT INTO activity_intervals (
        sync_id, session_ref, server_session_id, work_mode_interval_id, offline_lease_id,
        offline_lease_json, offline_lease_expires_at_utc, state, connectivity_state, started_at_utc, last_sampled_at_utc
      ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    `);
    const lease = authorization?.offlineLease;
    return insert.run(
      crypto.randomUUID(), sessionRef,
      authorization?.serverSessionId ?? null,
      authorization?.workModeIntervalId ?? null,
      lease?.lease_id ?? null,
      lease ? JSON.stringify(lease) : null,
      lease?.expires_at_utc ?? null,
      state, connectivityState, startedAt, startedAt,
    ).lastInsertRowid;
  }

  touch(sessionRef, sampledAt) {
    return this.database.prepare(`
      UPDATE activity_intervals SET last_sampled_at_utc = ?
      WHERE session_ref = ? AND ended_at_utc IS NULL
    `).run(sampledAt, sessionRef).changes;
  }

  end(sessionRef, endedAt, reason) {
    this.database.exec('BEGIN IMMEDIATE');
    try {
      const row = this.database.prepare(`
        SELECT sync_id, started_at_utc, last_sampled_at_utc
        FROM activity_intervals WHERE session_ref = ? AND ended_at_utc IS NULL
      `).get(sessionRef);
      if (!row) {
        this.database.exec('COMMIT');
        return 0;
      }

      const requestedEnd = Date.parse(endedAt);
      const start = Date.parse(row.started_at_utc);
      const effectiveEnd = new Date(Math.max(start, requestedEnd)).toISOString();
      const seconds = Math.max(0, Math.floor((Date.parse(effectiveEnd) - start) / 1000));
      const changed = this.database.prepare(`
        UPDATE activity_intervals
        SET ended_at_utc = ?, duration_seconds = ?, end_reason = ?
        WHERE sync_id = ? AND ended_at_utc IS NULL
      `).run(effectiveEnd, seconds, reason, row.sync_id).changes;
      this.database.exec('COMMIT');
      return changed;
    } catch (error) {
      this.database.exec('ROLLBACK');
      throw error;
    }
  }

  recoverOpenIntervals() {
    const open = this.database.prepare(`
      SELECT sync_id, started_at_utc, last_sampled_at_utc FROM activity_intervals WHERE ended_at_utc IS NULL
    `).all();
    const recover = this.database.prepare(`
      UPDATE activity_intervals SET ended_at_utc = ?, duration_seconds = ?, end_reason = 'app_restart'
      WHERE sync_id = ? AND ended_at_utc IS NULL
    `);
    this.database.exec('BEGIN IMMEDIATE');
    try {
      for (const row of open) {
        const end = new Date(Math.max(Date.parse(row.started_at_utc), Date.parse(row.last_sampled_at_utc))).toISOString();
        const seconds = Math.max(0, Math.floor((Date.parse(end) - Date.parse(row.started_at_utc)) / 1000));
        recover.run(end, seconds, row.sync_id);
      }
      this.database.exec('COMMIT');
    } catch (error) {
      this.database.exec('ROLLBACK');
      throw error;
    }
    return open.length;
  }

  recent(limit = 25) {
    return this.database.prepare(`
      SELECT sync_id, session_ref, state, connectivity_state, started_at_utc, ended_at_utc, duration_seconds, end_reason, sync_state, sync_rejection
      FROM activity_intervals ORDER BY id DESC LIMIT ?
    `).all(Math.max(1, Math.min(100, Math.trunc(limit))));
  }

  todaySummary(sinceUtcIso, untilUtcIso = new Date().toISOString(), idleThresholdSeconds = 300, sampleIntervalSeconds = 2) {
    const rows = this.database.prepare(`
      SELECT session_ref, state, connectivity_state, started_at_utc, last_sampled_at_utc, ended_at_utc, duration_seconds, end_reason, sync_state, sync_rejection, offline_lease_id, server_session_id
      FROM activity_intervals
      WHERE started_at_utc < ?
        AND COALESCE(ended_at_utc, last_sampled_at_utc) > ?
    `).all(untilUtcIso, sinceUtcIso);
    const dayStartMs = Date.parse(sinceUtcIso);
    const dayEndMs = Date.parse(untilUtcIso);
    const thresholdMs = Number.isInteger(idleThresholdSeconds) && idleThresholdSeconds > 0
      ? idleThresholdSeconds * 1000 : 300_000;
    const sampleInterval = Number.isInteger(sampleIntervalSeconds) && sampleIntervalSeconds >= 2 && sampleIntervalSeconds <= 5
      ? sampleIntervalSeconds : 5;
    // Heartbeat and lease checkpoints can leave a small timestamp gap even
    // though sampling continues in the same authorized session. Allow one
    // sample plus a second of scheduling jitter; explicit breaks, lock,
    // suspension, lost authorization, and offline intervals remain barriers.
    const continuityGapMs = sampleInterval * 1000 + 1000;
    const canBridgeGap = (gapMs, endReason) => gapMs <= 0
      || (gapMs <= continuityGapMs && CONTINUITY_CHECKPOINT_REASONS.has(endReason));
    const intervalRange = (row) => ({
      start: Date.parse(row.started_at_utc),
      end: Date.parse(row.ended_at_utc || row.last_sampled_at_utc),
      endReason: row.end_reason,
    });
    const connectedActive = rows.filter((row) => row.state === 'active' && row.connectivity_state === 'connected');
    const connectedIdle = rows.filter((row) => row.state === 'idle' && row.connectivity_state === 'connected');
    const idleRuns = [];
    for (const sessionRef of new Set(connectedIdle.map((row) => row.session_ref))) {
      const sessionRows = rows
        .filter((row) => row.session_ref === sessionRef)
        .sort((left, right) => Date.parse(left.started_at_utc) - Date.parse(right.started_at_utc));
      let currentRun = null;
      for (const row of sessionRows) {
        if (row.state !== 'idle' || row.connectivity_state !== 'connected') {
          currentRun = null;
          continue;
        }
        const range = intervalRange(row);
        const gapMs = currentRun ? range.start - currentRun.end : Number.POSITIVE_INFINITY;
        if (currentRun && canBridgeGap(gapMs, currentRun.endReason)) {
          currentRun.end = Math.max(currentRun.end, range.end);
          currentRun.endReason = range.endReason;
        } else {
          currentRun = { sessionRef, ...range };
          idleRuns.push(currentRun);
        }
      }
    }

    const retroactiveIdleRanges = [];
    for (const idleRun of idleRuns) {
      const idleStart = idleRun.start;
      const candidateStart = idleStart - thresholdMs;
      const hasBarrier = rows.some((row) => {
        if (row.session_ref !== idleRun.sessionRef
          || (row.state === 'active' && row.connectivity_state === 'connected')) return false;
        const range = intervalRange(row);
        return range.start < idleStart && range.end > candidateStart;
      });
      if (hasBarrier) continue;

      const priorActive = connectedActive
        .filter((row) => row.session_ref === idleRun.sessionRef)
        .map(intervalRange)
        .filter((range) => range.start < idleStart && range.end > candidateStart)
        .map((range) => ({
          start: Math.max(candidateStart, range.start),
          end: Math.min(idleStart, range.end),
          endReason: range.endReason,
        }))
        .sort((left, right) => left.start - right.start);
      let coveredUntil = candidateStart;
      let previousEndReason = null;
      for (const range of priorActive) {
        if (range.start > coveredUntil) {
          if (!canBridgeGap(range.start - coveredUntil, previousEndReason)) break;
          coveredUntil = range.start;
        }
        coveredUntil = Math.max(coveredUntil, range.end);
        previousEndReason = range.endReason;
        if (coveredUntil >= idleStart) break;
      }
      if (coveredUntil >= idleStart) retroactiveIdleRanges.push({ start: candidateStart, end: idleStart, sessionRef: idleRun.sessionRef });
    }

    retroactiveIdleRanges.sort((left, right) => left.sessionRef.localeCompare(right.sessionRef) || left.start - right.start);
    const mergedRetroactiveIdleRanges = [];
    for (const range of retroactiveIdleRanges) {
      const previous = mergedRetroactiveIdleRanges[mergedRetroactiveIdleRanges.length - 1];
      if (previous?.sessionRef === range.sessionRef && range.start <= previous.end) previous.end = Math.max(previous.end, range.end);
      else mergedRetroactiveIdleRanges.push({ ...range });
    }

    let activeMilliseconds = 0;
    let idleMilliseconds = 0;
    let unverifiedMilliseconds = 0;
    let pendingCount = 0;
    let syncedCount = 0;
    let rejectedCount = 0;
    for (const row of rows) {
      const intervalStartMs = Date.parse(row.started_at_utc);
      const intervalEndMs = Date.parse(row.ended_at_utc || row.last_sampled_at_utc);
      if (!Number.isFinite(intervalStartMs) || !Number.isFinite(intervalEndMs)) continue;
      const durationMs = Math.max(0, Math.min(intervalEndMs, dayEndMs) - Math.max(intervalStartMs, dayStartMs));
      if (row.connectivity_state !== 'connected') unverifiedMilliseconds += durationMs;
      else if (row.state === 'active') {
        const retroactiveIdleMs = mergedRetroactiveIdleRanges
          .filter((range) => range.sessionRef === row.session_ref)
          .reduce((total, range) => total + Math.max(0,
            Math.min(intervalEndMs, range.end) - Math.max(intervalStartMs, range.start)), 0);
        activeMilliseconds += Math.max(0, durationMs - retroactiveIdleMs);
      }
      const endedAtMs = Date.parse(row.ended_at_utc || '');
      if (row.ended_at_utc && endedAtMs >= dayStartMs && endedAtMs <= dayEndMs) {
        if (row.sync_state === 'synced') syncedCount += 1;
        else if (row.sync_rejection) rejectedCount += 1;
        else if (durationMs >= 1000) pendingCount += 1;
      }
    }
    for (const idleRun of idleRuns) {
      idleMilliseconds += Math.max(0,
        Math.min(idleRun.end, dayEndMs) - Math.max(idleRun.start, dayStartMs));
    }
    for (const range of mergedRetroactiveIdleRanges) {
      idleMilliseconds += Math.max(0,
        Math.min(range.end, dayEndMs) - Math.max(range.start, dayStartMs));
    }
    const activeSeconds = Math.floor(activeMilliseconds / 1000);
    const idleSeconds = Math.floor(idleMilliseconds / 1000);
    const unverifiedSeconds = Math.floor(unverifiedMilliseconds / 1000);
    const total = activeSeconds + idleSeconds;
    const productivityPercent = total > 0 ? Math.round((activeSeconds / total) * 100) : null;
    return { activeSeconds, idleSeconds, unverifiedSeconds, pendingCount, syncedCount, rejectedCount, productivityPercent };
  }

  pendingBatches(limit = 50) {
    const rows = this.database.prepare(`
      SELECT sync_id, server_session_id, work_mode_interval_id, offline_lease_id,
        offline_lease_json, state, connectivity_state, started_at_utc, ended_at_utc, end_reason
      FROM activity_intervals
      WHERE sync_state = 'pending' AND ended_at_utc IS NOT NULL
        AND sync_rejection IS NULL
        AND offline_lease_json IS NOT NULL AND server_session_id IS NOT NULL
      ORDER BY started_at_utc, id
      LIMIT ?
    `).all(Math.max(50, Math.min(1000, Math.trunc(limit) * 10)));
    const subSecondIds = [];
    const grouped = new Map();
    for (const row of rows) {
      const startMs = Date.parse(row.started_at_utc);
      const endMs = Date.parse(row.ended_at_utc);
      if (!Number.isFinite(startMs) || !Number.isFinite(endMs) || endMs - startMs < 1000) {
        subSecondIds.push(row.sync_id);
        continue;
      }
      const key = `${row.offline_lease_id}:${row.server_session_id}`;
      if (!grouped.has(key)) grouped.set(key, []);
      grouped.get(key).push(row);
    }
    if (subSecondIds.length > 0) this.markSynced(subSecondIds);
    const batchLimit = Math.max(1, Math.min(50, Math.trunc(limit)));
    return [...grouped.values()].flatMap((rows) => {
      const chunks = [];
      for (let offset = 0; offset < rows.length; offset += batchLimit) chunks.push(rows.slice(offset, offset + batchLimit));
      return chunks;
    });
  }

  markSynced(syncIds) {
    if (!Array.isArray(syncIds) || syncIds.length === 0) return 0;
    const statement = this.database.prepare(`
      UPDATE activity_intervals SET sync_state = 'synced'
      WHERE sync_id = ? AND sync_state = 'pending'
    `);
    this.database.exec('BEGIN IMMEDIATE');
    try {
      let changed = 0;
      for (const syncId of new Set(syncIds)) changed += statement.run(syncId).changes;
      this.database.exec('COMMIT');
      return changed;
    } catch (error) {
      this.database.exec('ROLLBACK');
      throw error;
    }
  }

  markRejected(syncIds, reason) {
    if (!Array.isArray(syncIds) || syncIds.length === 0) return 0;
    const safeReason = String(reason || 'The HRMS rejected this activity batch.').replace(/[\r\n\t]+/g, ' ').slice(0, 500);
    const statement = this.database.prepare(`
      UPDATE activity_intervals SET sync_rejection = ?
      WHERE sync_id = ? AND sync_state = 'pending' AND sync_rejection IS NULL
    `);
    this.database.exec('BEGIN IMMEDIATE');
    try {
      let changed = 0;
      for (const syncId of new Set(syncIds)) changed += statement.run(safeReason, syncId).changes;
      this.database.exec('COMMIT');
      return changed;
    } catch (error) {
      this.database.exec('ROLLBACK');
      throw error;
    }
  }

  close() {
    this.database.close();
  }
}

module.exports = { ActivityStore };
