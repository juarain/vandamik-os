import type { Metadata } from "next";

import { AuthCard } from "@/components/auth/auth-card";
import { ForgotPasswordForm } from "@/components/auth/forgot-password-form";

export const metadata: Metadata = { title: "Lupa password" };

export default function ForgotPasswordPage() {
  return (
    <AuthCard title="Lupa password" description="Buat password baru dalam dua langkah.">
      <ForgotPasswordForm />
    </AuthCard>
  );
}
