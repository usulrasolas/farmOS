#!/usr/bin/env python3
"""Cut one air photo into map tiles that the site can serve by itself.

See "Air photos on the map" in the README of this module. It needs Python 3.10
or newer with: pip install rasterio pillow

The area is rounded outward to whole tiles of zoom level 16, about 500 m (1/3
mile) wide at 36 degrees north, so that no tile inside it is cut off.
"""

import argparse
import io
import json
import math
import pathlib
import urllib.parse
import urllib.request

import numpy
from PIL import Image

TILE = 256
BLOCK_ZOOM = 16
MIN_ZOOM = 13
# Half the width of the web map's world, in its own meters (EPSG:3857).
EDGE = math.pi * 6378137


def tile_at(lon, lat, zoom):
    """Return the column and row of the tile that holds a point."""
    count = 2**zoom
    y = math.asinh(math.tan(math.radians(lat))) / math.pi
    return int((lon + 180) / 360 * count), int((1 - y) / 2 * count)


def tile_bounds(x, y, zoom):
    """Return the west, south, east and north edge of a tile."""
    size = 2 * EDGE / 2**zoom
    return (x * size - EDGE, EDGE - (y + 1) * size, (x + 1) * size - EDGE, EDGE - y * size)


def read_server(url, bounds, pixels):
    """Read a square from an ArcGIS image server."""
    query = urllib.parse.urlencode({
        'bbox': ','.join(map(str, bounds)),
        'bboxSR': 3857,
        'imageSR': 3857,
        'size': f'{pixels},{pixels}',
        'format': 'png',
        'interpolation': 'RSP_CubicConvolution',
        'f': 'image',
    })
    with urllib.request.urlopen(f'{url.rstrip("/")}/exportImage?{query}', timeout=120) as answer:
        return Image.open(io.BytesIO(answer.read())).convert('RGB')


def read_file(path, bounds, pixels):
    """Read a square from a GeoTIFF, which can be a web address."""
    import rasterio
    from rasterio.enums import Resampling
    from rasterio.vrt import WarpedVRT
    from rasterio.windows import from_bounds

    with rasterio.Env(GDAL_DISABLE_READDIR_ON_OPEN='EMPTY_DIR'), rasterio.open(path) as source:
        with WarpedVRT(source, crs='EPSG:3857', resampling=Resampling.cubic) as view:
            left, bottom, right, top = bounds
            if left < view.bounds.left or right > view.bounds.right or bottom < view.bounds.bottom or top > view.bounds.top:
                raise SystemExit('The photo does not cover the whole area.')
            data = view.read([1, 2, 3], window=from_bounds(*bounds, view.transform), out_shape=(3, pixels, pixels), resampling=Resampling.cubic)
    return Image.fromarray(numpy.moveaxis(data, 0, 2))


def moved(bounds, shift, lat):
    """Return where to read a square of a photo that has to move by a shift.

    The shift is in meters on the ground, to the east and to the north. The web
    map's own meters are longer than that by 1 / cos(latitude).
    """
    east, north = (meters / math.cos(math.radians(lat)) for meters in shift)
    return (bounds[0] - east, bounds[1] - north, bounds[2] - east, bounds[3] - north)


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('source', help='a GeoTIFF (file or web address), or an address that ends in /ImageServer')
    parser.add_argument('folder', type=pathlib.Path, help='new folder for the tiles; its name becomes part of their address')
    parser.add_argument('--area', nargs=4, type=float, required=True, metavar=('WEST', 'SOUTH', 'EAST', 'NORTH'), help='in degrees')
    parser.add_argument('--title', required=True, help='the name in the list of layers')
    parser.add_argument('--attribution', required=True, help='who made the photo, shown on the map')
    parser.add_argument('--zoom', type=int, default=19, help='the deepest zoom level: 19 is 0.24 m a pixel at 36 degrees, 18 is 0.49 m')
    parser.add_argument('--shift', nargs=2, type=float, default=(0, 0), metavar=('EAST', 'NORTH'), help='move the photo by this many meters on the ground, to line it up with another')
    parser.add_argument('--weight', type=int, default=0, help='a layer with a higher number lies on top')
    parser.add_argument('--visible', action='store_true', help='show it when a map opens')
    parser.add_argument('--quality', type=int, default=80)
    options = parser.parse_args()

    west, south, east, north = options.area
    if west >= east or south >= north or not BLOCK_ZOOM <= options.zoom <= 22:
        raise SystemExit('Check the area and the zoom level.')
    options.folder.mkdir(parents=True)

    first_x, first_y = tile_at(west, north, BLOCK_ZOOM)
    last_x, last_y = tile_at(east, south, BLOCK_ZOOM)
    columns, rows = last_x - first_x + 1, last_y - first_y + 1
    pixels = TILE * 2**(options.zoom - BLOCK_ZOOM)
    read = read_server if options.source.rstrip('/').endswith('/ImageServer') else read_file

    photo = Image.new('RGB', (columns * pixels, rows * pixels))
    for row in range(rows):
        for column in range(columns):
            bounds = tile_bounds(first_x + column, first_y + row, BLOCK_ZOOM)
            block = read(options.source, moved(bounds, options.shift, (south + north) / 2), pixels)
            # Servers answer with an even color where they have no photo.
            if max(high - low for low, high in block.getextrema()) < 8:
                raise SystemExit('The photo does not cover the whole area.')
            photo.paste(block, (column * pixels, row * pixels))

    left, top = first_x * pixels, first_y * pixels
    count = size = 0
    for zoom in range(options.zoom, MIN_ZOOM - 1, -1):
        for x in range(left // TILE, (left + photo.width - 1) // TILE + 1):
            for y in range(top // TILE, (top + photo.height - 1) // TILE + 1):
                box = (x * TILE - left, y * TILE - top, (x + 1) * TILE - left, (y + 1) * TILE - top)
                # Outside of the photo a tile stays see-through.
                inside = box[0] >= 0 and box[1] >= 0 and box[2] <= photo.width and box[3] <= photo.height
                tile = photo.crop(box) if inside else photo.convert('RGBA').crop(box)
                path = options.folder / str(zoom) / str(x) / f'{y}.webp'
                path.parent.mkdir(parents=True, exist_ok=True)
                tile.save(path, quality=options.quality, method=6)
                count += 1
                size += path.stat().st_size
        # Halve it for the next level. The edges are whole tiles of level 16, so
        # they still fall on whole pixels at level 13.
        if zoom > MIN_ZOOM:
            photo = photo.resize((photo.width // 2, photo.height // 2), Image.Resampling.BOX)
            left, top = left // 2, top // 2

    sw = tile_bounds(first_x, last_y, BLOCK_ZOOM)
    ne = tile_bounds(last_x, first_y, BLOCK_ZOOM)
    (options.folder / 'layer.json').write_text(json.dumps({
        'title': options.title,
        'attribution': options.attribution,
        'extent': [sw[0], sw[1], ne[2], ne[3]],
        'min_zoom': MIN_ZOOM,
        'max_zoom': options.zoom,
        'weight': options.weight,
        'visible': options.visible,
    }, indent=2, ensure_ascii=False) + '\n')
    print(f'{count} tiles, {size / 1e6:.1f} MB in {options.folder}')


if __name__ == '__main__':
    main()
