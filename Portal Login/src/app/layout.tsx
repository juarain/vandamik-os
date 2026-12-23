import { idID } from "@clerk/localizations";
import { ClerkProvider } from "@clerk/nextjs";
import type { Metadata, Viewport } from "next";
import { Plus_Jakarta_Sans } from "next/font/google";
import { Toaster } from "sonner";

import "./globals.css";

const jakarta = Plus_Jakarta_Sans({
  variable: "--font-jakarta",
  subsets: ["latin"],
  weight: ["400", "500", "600", "700"],
  display: "swap",
});

export const metadata: Metadata = {
  title: {
    default: "Van Damik OS",
    template: "%s · Van Damik OS",
  },
  description: "Portal masuk untuk seluruh aplikasi operasional Van Damik.",
  applicationName: "Van Damik OS",
  robots: { index: false, follow: false },
};

export const viewport: Viewport = {
  themeColor: "#f93903",
  width: "device-width",
  initialScale: 1,
};

export default function RootLayout({ children }: LayoutProps<"/">) {
  return (
    <html lang="id" className={`${jakarta.variable} h-full`}>
      <head>
        {/* Edge adds its own "show password" eye next to ours. Kept out of globals.css
            because the CSS build step drops this vendor-specific selector. */}
        <style>{"input::-ms-reveal,input::-ms-clear{display:none}"}</style>
      </head>
      <body className="min-h-full">
        <ClerkProvider
          localization={idID}
          signInUrl="/masuk"
          signUpUrl="/aktivasi-akun"
          appearance={{
            variables: {
              colorPrimary: "#e03302",
              colorForeground: "#1f2328",
              fontFamily: "var(--font-jakarta), system-ui, sans-serif",
              borderRadius: "0.625rem",
            },
          }}
        >
          {children}
          <Toaster position="top-center" richColors closeButton toastOptions={{ duration: 4000 }} />
        </ClerkProvider>
      </body>
    </html>
  );
}
