import type { Metadata } from "next";

import { AuthCard } from "@/components/auth/auth-card";
import { SignInForm } from "@/components/auth/sign-in-form";

export const metadata: Metadata = { title: "Masuk" };

export default function SignInPage() {
  return (
    <AuthCard
      title="Welcome to Van Damik OS"
      description="Masuk untuk mengakses aplikasi operasional Anda."
      footer={<>Belum punya akun? Akun dibuat oleh Owner atau Admin usaha Anda.</>}
    >
      <SignInForm />
    </AuthCard>
  );
}
