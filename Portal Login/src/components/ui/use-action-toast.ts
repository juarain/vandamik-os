"use client";

import { useActionState, useEffect, useRef, useTransition, type FormEvent } from "react";
import { toast } from "sonner";

import type { ActionState } from "@/lib/types";

/** Shows a success/error toast whenever a server action returns a new result. */
export function useActionToast(state: ActionState) {
  const lastNonce = useRef(state.nonce);

  useEffect(() => {
    if (!state.message || state.nonce === lastNonce.current) return;
    lastNonce.current = state.nonce;
    if (state.ok) {
      toast.success(state.message);
    } else {
      toast.error(state.message);
    }
  }, [state]);
}

export const INITIAL_ACTION_STATE: ActionState = { ok: true };

/**
 * Runs a server action from a form's onSubmit instead of its `action` prop.
 * With `action`, React resets every field once the action finishes — even
 * when the server rejected the input — so a typo would wipe the whole form
 * (or silently resubmit old values). Submitting inside a transition keeps
 * what the user typed and still exposes `pending` and the returned state.
 */
export function useFormAction(action: (state: ActionState, formData: FormData) => Promise<ActionState>) {
  const [state, dispatch, pending] = useActionState(action, INITIAL_ACTION_STATE);
  const [, startTransition] = useTransition();
  useActionToast(state);

  const onSubmit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    const formData = new FormData(event.currentTarget);
    startTransition(() => dispatch(formData));
  };

  return [state, onSubmit, pending] as const;
}
