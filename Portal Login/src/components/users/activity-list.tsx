import { History } from "lucide-react";

import { formatDateTime } from "@/lib/format";
import { describeAudit } from "@/lib/labels";
import type { AuditEntry } from "@/lib/types";

export function ActivityList({ entries, empty = "Belum ada aktivitas." }: { entries: AuditEntry[]; empty?: string }) {
  if (entries.length === 0) {
    return (
      <p className="flex items-center gap-2 text-sm text-ink-subtle">
        <History className="size-4" aria-hidden="true" /> {empty}
      </p>
    );
  }

  return (
    <ol className="space-y-3">
      {entries.map((entry) => (
        <li key={entry.id} className="flex gap-3">
          <span className="mt-2 size-2 shrink-0 rounded-full bg-brand/70" aria-hidden="true" />
          <div className="min-w-0">
            <p className="text-sm text-ink">{describeAudit(entry)}</p>
            <p className="text-xs text-ink-subtle">
              {formatDateTime(entry.created_at)}
              {entry.ip_address ? ` · IP ${entry.ip_address}` : ""}
            </p>
          </div>
        </li>
      ))}
    </ol>
  );
}
