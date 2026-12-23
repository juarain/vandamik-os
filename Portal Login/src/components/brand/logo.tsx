"use client";

import Image, { type ImageLoaderProps } from "next/image";

import { cn } from "@/lib/cn";

// The official Van Damik logo, served by Cloudinary. The loader only asks
// Cloudinary for the right size and the best format (AVIF/WebP); the logo
// itself is never altered.
const CLOUDINARY_BASE = "https://res.cloudinary.com/hy5s7hdp/image/upload";
const LOGO_PATH = "v1793431565/Van_Damik_Portal_Login_axqtaw.webp";

function cloudinaryLoader({ width, quality }: ImageLoaderProps): string {
  return `${CLOUDINARY_BASE}/f_auto,q_${quality ?? "auto"},w_${width}/${LOGO_PATH}`;
}

export function Logo({ size = 40, className, priority = false }: { size?: number; className?: string; priority?: boolean }) {
  return (
    <Image
      loader={cloudinaryLoader}
      src={LOGO_PATH}
      alt="Van Damik"
      width={size}
      height={size}
      priority={priority}
      className={cn("shrink-0 rounded-[22%] shadow-sm", className)}
      style={{ width: size, height: size }}
    />
  );
}
