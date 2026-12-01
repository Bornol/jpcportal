/**
 * DepartmentsPage.tsx
 *
 * Read-only department directory for the legacy `/departments` route used by
 * HR, Department Heads and Employees. Admin users are redirected to the
 * consolidated People Management tab (/admin/people/departments), which keeps
 * the full create/edit/assign controls.
 *
 * The directory reads from the permission-scoped `/api/v1/departments*`
 * endpoints so non-admin roles no longer hit the admin-only API group.
 */
import AdminPeopleDepartmentsPage from './admin/AdminPeopleDepartmentsPage'

export default function DepartmentsPage() {
  return <AdminPeopleDepartmentsPage readOnly />
}
