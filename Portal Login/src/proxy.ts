import { clerkMiddleware, createRouteMatcher } from "@clerk/nextjs/server";
import { NextResponse, type NextFetchEvent, type NextRequest } from "next/server";

// Next.js 16 calls this file "proxy" (formerly middleware). It runs before
// every page: visitors without a Clerk session are sent to /masuk, so no
// portal page can be opened without logging in.

const isPublicRoute = createRouteMatcher(["/masuk(.*)", "/lupa-password(.*)", "/aktivasi-akun(.*)", "/api/health"]);
const isSignInPage = createRouteMatcher(["/masuk(.*)", "/lupa-password(.*)"]);

const appUrl = process.env.NEXT_PUBLIC_APP_URL?.replace(/\/+$/, "");
const jwtKey = process.env.CLERK_JWT_KEY;

const withClerk = clerkMiddleware(
  async (auth, request) => {
    if (isSignInPage(request)) {
      const { userId } = await auth();
      if (userId) {
        return NextResponse.redirect(new URL("/dashboard", request.url));
      }
      return;
    }
    if (!isPublicRoute(request)) {
      await auth.protect();
    }
  },
  {
    signInUrl: "/masuk",
    signUpUrl: "/aktivasi-akun",
    // Only accept session tokens minted for this portal's own address.
    ...(appUrl ? { authorizedParties: [appUrl] } : {}),
    // Optional PEM public key: verifies sessions without a network call.
    ...(jwtKey ? { jwtKey } : {}),
  },
);

export default function proxy(request: NextRequest, event: NextFetchEvent) {
  // Freshly deployed without Clerk keys: show what is missing instead of a bare 500 error.
  const missing = [
    !process.env.NEXT_PUBLIC_CLERK_PUBLISHABLE_KEY && "NEXT_PUBLIC_CLERK_PUBLISHABLE_KEY",
    !process.env.CLERK_SECRET_KEY && "CLERK_SECRET_KEY",
  ].filter((name): name is string => Boolean(name));

  if (missing.length > 0) {
    // The health check must keep answering so setup problems can be diagnosed.
    return request.nextUrl.pathname === "/api/health" ? NextResponse.next() : setupRequired(missing);
  }

  return withClerk(request, event);
}

function setupRequired(missing: string[]) {
  const items = missing.map((name) => `<li><code>${name}</code></li>`).join("");
  const html = `<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Portal belum dikonfigurasi · Van Damik OS</title>
<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#faf9f7;color:#1f2328;font:15px/1.6 system-ui,-apple-system,"Segoe UI",sans-serif;padding:16px}main{max-width:520px;background:#fff;border:1px solid #e8e5e0;border-radius:16px;padding:28px}h1{font-size:22px;margin:0 0 8px}code{background:#fff4ef;color:#9a2302;padding:1px 6px;border-radius:6px;font-size:13px}li{margin:4px 0}p{color:#565c66}</style></head>
<body><main><h1>Portal belum dikonfigurasi</h1><p>Van Damik OS sudah terpasang di Vercel, tetapi kunci login Clerk belum diisi. Tambahkan di Vercel → Project → Settings → Environment Variables:</p><ul>${items}</ul><p>Setelah disimpan, buka tab Deployments → Redeploy. Panduan lengkap: <code>docs/PANDUAN-SETUP.md</code> bagian D.</p></main></body></html>`;

  return new NextResponse(html, {
    status: 503,
    headers: { "Content-Type": "text/html; charset=utf-8", "Cache-Control": "no-store" },
  });
}

export const config = {
  matcher: [
    // Skip Next.js internals and static files, unless found in search params.
    "/((?!_next|[^?]*\\.(?:html?|css|js(?!on)|jpe?g|webp|png|gif|svg|ttf|woff2?|ico|csv|docx?|xlsx?|zip|webmanifest)).*)",
    "/(api|trpc)(.*)",
    // Clerk's Frontend API proxy (production instances on *.vercel.app): always run, even for .js files.
    "/__clerk/(.*)",
  ],
};
