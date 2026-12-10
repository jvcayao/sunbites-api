# Frontend Standards — Sunbites Next.js Apps

Applies to both Next.js projects:
- `~/sunbites-portal` — parent portal
- `~/sunbites-pos` — POS & administrative app

These rules govern all frontend code. They work alongside the `clean-code-architect`, `react-expert`, and `appsec-vulnerability-assessor` agents. Important clarification: **`react-expert` applies only to React patterns inside Client Components** — it has no knowledge of Next.js App Router Server Components. When in doubt, defer to these rules for Next.js-specific decisions.

---

## Component Template

```typescript
interface Props {
  // typed props — always explicit, no `any`
  className?: string;
}

export function ComponentName({ className, ...props }: Props) {
  return <div className={cn("base-classes", className)}>{/* content */}</div>;
}
```

- Props interface defined above the component in the same file
- `className?: string` included on all presentational components to allow composition
- `cn()` used for all conditional or merged class strings
- Named exports only — no default exports for components

---

## Server vs Client Components

Both apps authenticate with a bearer token kept in the browser (`lib/store/auth.ts`,
`sessionStorage`), never on the server, so every `page.tsx` is a thin **server shell** with
no server-side fetch — it renders one Client Component and nothing else:

```
// app/(kitchen)/students/page.tsx — the whole file
import { StudentsScreen } from "./_components/students-screen";

export default function StudentsPage() {
  return <StudentsScreen />;
}

// app/(kitchen)/students/_components/students-screen.tsx
"use client";

export function StudentsScreen() {
  const { data } = useStudents(); // TanStack Query, client-side
  // ...
}
```

`page.tsx` stays a Server Component only because Next requires one at that file; it does no
server work. All real logic — data fetching, state, interaction — lives in the `_components/`
screen Client Component underneath it. This is a deliberate exception to the usual Next.js App
Router default (server-fetch-by-default), not a stylistic choice: don't add `await` or a data
call to a `page.tsx` here, and don't treat this project as a counterexample to the general rule
in a codebase whose auth token lives on the server instead.

Six `page.tsx` across both apps don't follow the shell shape, and don't need to — none is a
counterexample to the token constraint above, they just don't have the problem it solves:
- Three are a plain `redirect()` and nothing else: POS `app/page.tsx` and `app/(pos)/page.tsx`,
  portal `app/page.tsx`.
- Portal's `(public)/pre-register/page.tsx` is public and unauthenticated — no token to avoid —
  so it's a real static Server Component with a `metadata` export.
- Portal's `(auth)/activate/page.tsx` and `(auth)/reset-password/page.tsx` wrap their client form
  in `<Suspense fallback={<Skeleton .../>}>`, needed because the form reads `useSearchParams()`,
  not because of a server fetch.

---

## Hook Conventions

- File: `hooks/use-{name}.ts` — kebab-case, prefixed with `use-`
- Function: `useNoun()` or `useVerbNoun()` — e.g. `useStudents()`, `useRecordPayment()`
- Return an **object** (not array) for 3+ return values: `{ data, isLoading, error }`
- TanStack Query hooks wrap all domain API functions — **never** raw `fetch + useState` for server data
- Keep hooks pure — no side effects outside `useEffect`

```typescript
// hooks/use-student-payments.ts
export function useStudentPayments(studentId: number) {
  return useQuery({
    queryKey: ["student-payments", studentId],
    queryFn: () => paymentApi.getByStudent(studentId),
  });
}
```

---

## Page & Route Structure

Every route segment should provide:

```
app/
  (auth)/
    login/
      page.tsx
  (dashboard)/
    students/
      page.tsx          ← required
      error.tsx         ← error boundary UI
      [id]/
        page.tsx
```

- `page.tsx` — main page component (a thin server shell; see Server vs Client Components)
- `error.tsx` — must be a Client Component (`"use client"`); shows user-friendly error UI
- `loading.tsx` is not used — see Error & Loading States below for why and what replaces it
- Route groups `(auth)`, `(dashboard)` for layout variations without affecting the URL

---

## Forms

- Controlled components with `useState` for form field state
- **Zod 4** validation schemas in `lib/validation/{domain}.ts`
- Use `schema.safeParse()` — never `.parse()` (throws instead of returning errors)
- Show field-level errors from `result.error.errors`
- Disable submit button while mutation is pending
- Reset form on successful submission

```typescript
// lib/validation/enrollment.ts
import { z } from "zod";

export const enrollStudentSchema = z.object({
  firstName: z.string().min(1, "First name is required"),
  lastName: z.string().min(1, "Last name is required"),
  studentNumber: z.string().min(1, "Student number is required"),
  gradeLevel: z.string(),
  studentType: z.enum(["subscription", "non_subscription"]),
});

export type EnrollStudentData = z.infer<typeof enrollStudentSchema>;
```

```typescript
// In the form component
const result = enrollStudentSchema.safeParse(formData);
if (!result.success) {
  setErrors(result.error.flatten().fieldErrors);
  return;
}
await mutation.mutateAsync(result.data);
```

---

## API Service Layer

All API calls go through typed service modules in `lib/api/`. Never call `fetch` directly in a component or hook.

```
lib/
  api/
    client.ts           ← base fetch wrapper with auth headers + error handling
    students.ts
    payments.ts
    wallet.ts
    enrollment.ts
```

```typescript
// lib/api/students.ts
export const studentApi = {
  list: (params?: StudentListParams) =>
    apiClient.get<PaginatedResponse<Student>>("/students", { params }),

  show: (id: number) =>
    apiClient.get<Student>(`/students/${id}`),
};
```

The `apiClient` in `client.ts` handles:
- Attaching the Sanctum Bearer token to every request
- Base URL from `process.env.NEXT_PUBLIC_API_URL`
- Parsing error responses into a typed `ApiError`
- Triggering auth logout on 401 responses

---

## Styling

- **Tailwind utility classes only** — no CSS modules, no inline styles
- Use `cn()` (from `lib/utils.ts`) for conditional and merged classes
- Responsive-first: `base` → `sm:` → `md:` → `lg:` → `xl:`
- Color tokens are defined as CSS variables in `globals.css` using Tailwind v4 `@theme` — use semantic tokens (`bg-primary`, `text-muted-foreground`, `border-border`) not hardcoded colors
- shadcn/ui components are the base — extend via `className` prop, don't fork the component source

```typescript
// Correct
<div className={cn("rounded-lg border bg-card p-4", isActive && "border-primary")}>

// Wrong — no inline styles, no arbitrary hex values
<div style={{ backgroundColor: "#f97316" }}>
```

---

## Imports

Group order with a blank line between each group:

1. React / Next.js core (`react`, `next/navigation`, `next/image`)
2. External packages (`@tanstack/react-query`, `zod`, `zustand`)
3. Internal aliases (`@/components/...`, `@/hooks/...`, `@/lib/...`)
4. Types — use `import type` keyword

```typescript
import { useState } from "react";
import { useRouter } from "next/navigation";

import { useQuery } from "@tanstack/react-query";
import { z } from "zod";

import { Button } from "@/components/ui/button";
import { useStudents } from "@/hooks/use-students";
import { studentApi } from "@/lib/api/students";

import type { Student } from "@/types/student";
```

---

## State Management

- **Server state** (API data): TanStack Query — `useQuery` / `useMutation`
- **Local UI state** (toggles, form values, modals open/closed): `useState` or `useReducer`
- **Cross-cutting client state** (auth session, active branch, theme): Zustand store in `lib/store/`
- Do **not** use React Context for server data — that's TanStack Query's job

---

## Error & Loading States

Every screen component (the Client Component under `_components/`, not `page.tsx`) handles
loading, error and empty states itself, from TanStack Query's own flags — there is no
`loading.tsx` convention here (see below) and no shared `ErrorMessage`/`EmptyState` component:

```typescript
if (isLoading) return <StudentListSkeleton />;
if (error) return <p className="text-destructive">Failed to load students.</p>;
if (!students?.length) return <p className="text-muted-foreground">No students found.</p>;

return <StudentList students={students} />;
```

- Skeleton components are preferred over spinners for list/table data; build the message
  inline or as a small local component — don't import `ErrorMessage`/`EmptyState` from
  `components/ui/`, which don't exist in either app
- Never show raw error objects or stack traces to users
- `error.tsx` / `global-error.tsx` (one per app) are the route-level crash boundary for an
  unhandled exception, not the pattern above: they receive `{ error, retry }`, show a generic
  "Something went wrong" screen, and `retry` re-renders the segment (Next 16.5's `retry` is the
  primary recovery prop; `reset` still exists but is secondary)
- `loading.tsx` is not used in either app: every `page.tsx` is a synchronous shell with no
  server-side async work to suspend on, so a route-level loading boundary has nothing to catch.
  Each screen's own `isLoading` branch above is what the user actually sees while data loads.
- One unrelated exception exists and is fine: portal's `(auth)/activate/page.tsx` and
  `(auth)/reset-password/page.tsx` wrap their form in `<Suspense fallback={<Skeleton .../>}>`
  directly in `page.tsx`. That's not the `loading.tsx` convention above — it's a Suspense
  boundary needed because the form reads `useSearchParams()`, and it's inline because only
  these two pages need it.

---

## TypeScript Rules

- **No `any`**, with one narrow exception: a generic setter prop (`set<K extends keyof
  Values>(key: K, value: ...) => void`) whose value type can't be related across two
  independently generic-parameterized callers — `unknown` fails `tsc` here the same way a
  concrete type does, because the real setter's parameter type isn't a supertype of `unknown`
  under contravariant checking. Each of the 5 sites in `components/users/*-section.tsx` carries
  a reasoned `eslint-disable @typescript-eslint/no-explicit-any` comment; don't reach for `any`
  for any other reason, and don't copy the pattern without hitting the same specific
  contravariance problem first.
- All component props have explicit interfaces or inline types
- All API response shapes have types in `types/{domain}.ts`
- Use `type` for object shapes and unions; `interface` for extensible contracts
- Enable strict mode in `tsconfig.json` — no exceptions

---

## What Not to Do

- No Inertia.js patterns (`usePage`, `router.visit`, Inertia `<Link>`, `useForm` from Inertia)
- No Wayfinder imports (`@/actions/`, `@/routes/`) — these don't exist in the Next.js apps
- No `console.log` in committed code
- No hardcoded API URLs — always `process.env.NEXT_PUBLIC_API_URL`
- No secrets or tokens in `NEXT_PUBLIC_` environment variables
- No `localStorage` for storing auth tokens
- No direct `fetch()` calls in components — use the service layer
