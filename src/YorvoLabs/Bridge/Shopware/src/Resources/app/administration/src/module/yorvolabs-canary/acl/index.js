/**
 * Makes Canary's permissions assignable in Settings → Users & permissions →
 * Roles → Additional permissions:
 *   - canary.viewer   → canary:viewer   (open the dashboard, read everything)
 *   - canary.operator → canary:operator (reset OPcache, clear caches); includes viewer
 * Administrators have every permission.
 */
Shopware.Service('privileges').addPrivilegeMappingEntry({
    category: 'additional_permissions',
    parent: null,
    key: 'canary',
    roles: {
        viewer: {
            privileges: ['canary:viewer'],
            dependencies: [],
        },
        operator: {
            privileges: ['canary:viewer', 'canary:operator'],
            dependencies: ['canary.viewer'],
        },
    },
});
