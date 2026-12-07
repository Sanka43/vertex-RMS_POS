import { Link } from 'react-router-dom'
import { Notice } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'

export default function ReadOnlyNote() {
  const { branchesFor } = useAuth()
  return branchesFor('menu.manage').length ? (
    <Notice>The menu is shared by all branches. You can change prices and availability for your branch on the <Link className="underline" to="/admin/branch-menu">Branch menu</Link> page.</Notice>
  ) : (
    <Notice>You can view the menu. Ask an owner or manager to change it.</Notice>
  )
}
