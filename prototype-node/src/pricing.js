// Pure pricing rules from the firm's Schedule of Fees. No DB, no I/O. All money is integer cents (ZAR, ex-VAT).
// Every rate comes in through the `fees` argument (loaded from the Fees settings page, see db.js loadFees),
// so changing a fee never needs a code change.

// How time under each activity is priced.
export const BASES = {
  hourly: 'Hourly rate',
  short_drafting: 'Per page if under the short-drafting limit, else hourly',
  flat: 'Fixed-fee contract (covered by the flat fee or a bundle credit)',
  non_billable: 'Not billed',
};

// The Schedule of Fees as shipped. Seeds a new database; after that the Fees page is the source of truth.
export const DEFAULT_FEES = {
  settings: {
    default_hourly_cents: 175000, // R1,750/hour: starting rate for fee-earners
    per_page_cents: 18500, // R185/page
    words_per_page: 450,
    short_limit_minutes: 15,
    flat_fee_cents: 200000, // R2,000 per standard contract
    max_revision_rounds: 2,
    vat_rate: 0.15,
    rounding: 'up', // up | nearest | down, applied to each log
  },
  activities: [
    { key: 'complex_drafting', label: 'Complex drafting / redline', basis: 'hourly' },
    { key: 'consultation', label: 'Consultation / meeting / call', basis: 'hourly' },
    { key: 'research', label: 'Legal research', basis: 'hourly' },
    { key: 'short_drafting', label: 'Short drafting / substantive email', basis: 'short_drafting' },
    { key: 'standard_contract', label: 'Standard contract (fixed fee)', basis: 'flat' },
    { key: 'non_billable', label: 'Non-billable / admin', basis: 'non_billable' },
  ],
  // Schedule section 2. The last tier applies to its count or more.
  tiers: [
    { contracts: 2, name: 'Essentials Pack', discount: '10%', rate_cents: 180000, months: 3 },
    { contracts: 4, name: 'Startup / Launch Pack', discount: '15%', rate_cents: 170000, months: 6 },
    { contracts: 6, name: 'Scale-Up Pack', discount: '20%', rate_cents: 160000, months: 9 },
    { contracts: 10, name: 'Enterprise Suite', discount: '25%', rate_cents: 150000, months: 12 },
  ],
};

/** Tier for a contract count: the largest tier whose minimum is met. Null when none is. */
export function bundleTierFor(contracts, tiers) {
  const eligible = tiers.filter((t) => contracts >= t.contracts).sort((a, b) => a.contracts - b.contracts);
  return eligible.length ? eligible[eligible.length - 1] : null;
}

// Rounding is applied per log. Any log of at least one second bills at least one minute.
export function billableMinutes(seconds, rounding = 'up') {
  if (seconds <= 0) return 0;
  const exact = seconds / 60;
  const rounded = rounding === 'down' ? Math.floor(exact) : rounding === 'nearest' ? Math.round(exact) : Math.ceil(exact);
  return Math.max(1, rounded);
}

// Exact rate/60 per minute, rounded to the cent once per line (the schedule's R29.17/min is itself rounded).
export function hourlyCents(minutes, rateCents) {
  return Math.round((minutes * rateCents) / 60);
}

/** Words to billable pages: nearest half page, minimum half. */
export function pagesFromWords(words, wordsPerPage) {
  return Math.max(0.5, Math.round((words / wordsPerPage) * 2) / 2);
}

export function totals(subtotalCents, vatRate) {
  const vat = Math.round(subtotalCents * vatRate);
  return { subtotal_cents: subtotalCents, vat_cents: vat, total_cents: subtotalCents + vat };
}

/**
 * Prices unbilled, stopped time logs.
 * Each log: { id, date, activity, duration_seconds, words, document_id, rate_cents, matter_ref,
 *             contract: { hourly_notice_at, bundle_id } | null, started_at }
 * Returns lines: { key, kind, log_ids, date, description, minutes, qty, unit_cents, amount_cents, flag? }
 *   kind: hourly | per_page | covered. A line with `flag` cannot be approved until overridden.
 */
export function priceLogs(logs, fees) {
  const lines = [];
  const shortGroups = new Map(); // document_id (or log id when no document) -> logs
  const minutesOf = (log) => billableMinutes(log.duration_seconds, fees.rounding);
  const hourlyLine = (log, description) => {
    const minutes = minutesOf(log);
    return {
      key: `log:${log.id}`, kind: 'hourly', log_ids: [log.id], date: log.date, description,
      minutes, qty: null, unit_cents: log.rate_cents, amount_cents: hourlyCents(minutes, log.rate_cents),
    };
  };

  for (const log of logs) {
    const act = fees.activities[log.activity];
    if (!act || act.basis === 'non_billable') continue;
    const description = `${act.label} — ${log.matter_ref}`;

    if (act.basis === 'flat') {
      const noticed = log.contract && log.contract.hourly_notice_at && log.started_at >= log.contract.hourly_notice_at;
      if (noticed) {
        lines.push(hourlyLine(log, description + ' (beyond fixed-fee scope)'));
      } else {
        const why = log.contract && log.contract.bundle_id ? 'covered by bundle credit' : 'included in fixed fee';
        lines.push({
          key: `log:${log.id}`, kind: 'covered', log_ids: [log.id], date: log.date,
          description: `${description} (${why})`, minutes: minutesOf(log), qty: null, unit_cents: null, amount_cents: 0,
        });
      }
    } else if (act.basis === 'short_drafting') {
      const groupKey = log.document_id || `log:${log.id}`;
      if (!shortGroups.has(groupKey)) shortGroups.set(groupKey, []);
      shortGroups.get(groupKey).push(log);
    } else {
      lines.push(hourlyLine(log, description));
    }
  }

  // Short drafting: under the limit in total on a document -> per page, otherwise hourly per log.
  for (const [groupKey, group] of shortGroups) {
    const totalSeconds = group.reduce((sum, l) => sum + l.duration_seconds, 0);
    if (totalSeconds >= fees.short_limit_minutes * 60) {
      for (const log of group) lines.push(hourlyLine(log, `${fees.activities[log.activity].label} — ${log.matter_ref}`));
      continue;
    }
    const first = group[0];
    const words = group.reduce((sum, l) => sum + (l.words || 0), 0);
    const line = {
      key: `doc:${groupKey}`, kind: 'per_page', log_ids: group.map((l) => l.id), date: first.date,
      description: `${fees.activities[first.activity].label} — ${first.matter_ref}`,
      minutes: group.reduce((sum, l) => sum + minutesOf(l), 0), qty: null, unit_cents: fees.per_page_cents, amount_cents: 0,
    };
    if (words > 0) {
      line.qty = pagesFromWords(words, fees.words_per_page);
      line.amount_cents = Math.round(line.qty * fees.per_page_cents);
    } else {
      line.flag = 'Word count missing: enter it on the log, or override this line';
    }
    lines.push(line);
  }

  return lines.sort((a, b) => a.date.localeCompare(b.date) || a.key.localeCompare(b.key));
}
