import RolesIndex from './Index';

/** Deep link to one role: the list with that role's editor already open. */
export default function RoleShow(props: React.ComponentProps<typeof RolesIndex>) {
    return <RolesIndex {...props} />;
}
