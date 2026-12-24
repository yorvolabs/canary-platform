import './acl';
import './page/canary-overview';

const { Module } = Shopware;

// Shopware loads src/snippet/<locale>.json itself; 6.8 rejects a `snippets` property here.
Module.register('yorvolabs-canary', {
    type: 'plugin',
    name: 'yorvoLabsCanary.general.name',
    title: 'yorvoLabsCanary.general.name',
    description: 'yorvoLabsCanary.general.description',
    color: '#ff6900',
    icon: 'regular-cog',

    routes: {
        overview: {
            component: 'canary-overview',
            path: 'overview',
            meta: {
                privilege: 'canary.viewer',
            },
        },
    },

    navigation: [{
        label: 'yorvoLabsCanary.general.name',
        color: '#ff6900',
        path: 'yorvolabs.canary.overview',
        icon: 'regular-cog',
        parent: 'sw-settings',
        position: 90,
        privilege: 'canary.viewer',
    }],
});
