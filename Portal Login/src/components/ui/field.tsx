import { ChevronDown } from "lucide-react";
import type { InputHTMLAttributes, ReactNode, SelectHTMLAttributes } from "react";

import { cn } from "@/lib/cn";

export const inputClasses =
  "block w-full rounded-[10px] border border-line-strong bg-surface px-3.5 h-11 text-ink placeholder:text-ink-subtle " +
  "transition-colors focus:border-brand focus:outline-none focus:ring-4 focus:ring-brand/15 " +
  "disabled:bg-canvas disabled:text-ink-subtle aria-[invalid=true]:border-danger aria-[invalid=true]:focus:ring-danger/15";

export function Label({ htmlFor, children, optional }: { htmlFor: string; children: ReactNode; optional?: boolean }) {
  return (
    <label htmlFor={htmlFor} className="mb-1.5 flex items-center gap-1.5 text-sm font-semibold text-ink">
      {children}
      {optional && <span className="font-normal text-ink-subtle">(opsional)</span>}
    </label>
  );
}

export function FieldError({ id, message }: { id: string; message?: string }) {
  if (!message) return null;
  return (
    <p id={id} className="mt-1.5 text-sm text-danger">
      {message}
    </p>
  );
}

export function Hint({ children }: { children: ReactNode }) {
  return <p className="mt-1.5 text-sm text-ink-subtle">{children}</p>;
}

interface TextFieldProps extends InputHTMLAttributes<HTMLInputElement> {
  id: string;
  label: string;
  error?: string;
  hint?: ReactNode;
  optional?: boolean;
}

export function TextField({ id, label, error, hint, optional, className, ...props }: TextFieldProps) {
  return (
    <div className={className}>
      <Label htmlFor={id} optional={optional}>
        {label}
      </Label>
      <input
        id={id}
        className={inputClasses}
        aria-invalid={error ? true : undefined}
        aria-describedby={error ? `${id}-error` : undefined}
        {...props}
      />
      <FieldError id={`${id}-error`} message={error} />
      {hint && !error && <Hint>{hint}</Hint>}
    </div>
  );
}

interface SelectFieldProps extends SelectHTMLAttributes<HTMLSelectElement> {
  id: string;
  label: string;
  error?: string;
  hint?: ReactNode;
}

export function SelectField({ id, label, error, hint, className, children, ...props }: SelectFieldProps) {
  return (
    <div className={className}>
      <Label htmlFor={id}>{label}</Label>
      <NativeSelect id={id} aria-invalid={error ? true : undefined} {...props}>
        {children}
      </NativeSelect>
      <FieldError id={`${id}-error`} message={error} />
      {hint && !error && <Hint>{hint}</Hint>}
    </div>
  );
}

export function NativeSelect({ className, children, ...props }: SelectHTMLAttributes<HTMLSelectElement>) {
  return (
    <div className={cn("relative", className)}>
      <select className={cn(inputClasses, "appearance-none pr-10")} {...props}>
        {children}
      </select>
      <ChevronDown className="pointer-events-none absolute right-3 top-1/2 size-4 -translate-y-1/2 text-ink-muted" aria-hidden="true" />
    </div>
  );
}
