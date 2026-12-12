(function () {
    const baseUrl = new URL(directoristOpenStreetMapAssets.baseUrl, document.baseURI);
    const assetUrl = (path) => new URL(path, baseUrl).href;
    const subgroup = 'leaflet.featuregroup.subgroup';

    // Leaflet and its stylesheet are already registered by the asset loader.
    window.bundle1 = new manageLibsVersions.Bundle({
        name: 'bundle1',
        libs: [
            {
                name: 'leaflet.markercluster',
                mandatory: true,
                versions: [{
                    name: '1.3.0',
                    defaultVersion: true,
                    assets: [
                        { type: 'stylesheet', path: assetUrl('leaflet-markercluster-1.3.0/MarkerCluster.css') },
                        { type: 'stylesheet', path: assetUrl('leaflet-markercluster-1.3.0/MarkerCluster.Default.css') },
                        { type: 'script', path: assetUrl('leaflet-markercluster-1.3.0/leaflet.markercluster-src.js') },
                    ],
                }],
            },
            {
                name: subgroup,
                mandatory: true,
                versions: [{
                    name: 'local',
                    defaultVersion: true,
                    assets: [
                        { type: 'script', path: assetUrl('leaflet-featuregroup-subgroup-1.0.1/leaflet.featuregroup.subgroup.js') },
                    ],
                }],
            },
        ],
    });

    // The map runtime calls this before loading the subgroup. It ships with Core.
    window.bundle1.getLibVersion(subgroup, 'local').checkAssetsAvailability = () => Promise.resolve();
})();
