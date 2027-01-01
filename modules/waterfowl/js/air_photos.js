/**
 * @file
 * Puts air photos that the site serves by itself on farmOS maps.
 */

((Drupal, drupalSettings) => {
  farmOS.map.behaviors.air_photos = {
    // Before the other behaviors, so that locations lie on top of the photos.
    weight: -50,

    attach(instance) {
      drupalSettings.farm_map.behaviors.air_photos.layers.forEach((photo) => {
        const layer = instance.addLayer('xyz', {
          title: photo.title,
          url: photo.url,
          attribution: photo.attribution,
          group: Drupal.t('Air photos'),
          visible: photo.visible,
        });

        // The map asks for tiles of every zoom level, and has no option to
        // change that. Replace the source with one that knows which levels there
        // are, so that closer up the map enlarges the deepest one.
        const source = layer.getSource();
        layer.setSource(
          new source.constructor({
            url: photo.url,
            attributions: [photo.attribution],
            minZoom: photo.min_zoom,
            maxZoom: photo.max_zoom,
          }),
        );
        layer.setExtent(photo.extent);
      });
    },
  };
})(Drupal, drupalSettings);
