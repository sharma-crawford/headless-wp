import { redirect } from "next/navigation";

/** Manage opens on People; that page says who may see it. */
export default function ManagePage() {
  redirect("/manage/people");
}
