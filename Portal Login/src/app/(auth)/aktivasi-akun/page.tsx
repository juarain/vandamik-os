import type { Metadata } from "next";
import { Suspense } from "react";

import { ActivateAccountForm, ActivationLoading } from "@/components/auth/activate-account-form";
import { AuthCard } from "@/components/auth/auth-card";

export const metadata: Metadata = { title: "Aktivasi akun" };

export default function ActivateAccountPage() {
  return (
    <AuthCard title="Aktivasi akun" description="Selamat datang di Van Damik OS.">
      {/* The form reads the invitation ticket from the URL, so it renders at request time. */}
      <Suspense fallback={<ActivationLoading />}>
        <ActivateAccountForm />
      </Suspense>
    </AuthCard>
  );
}
