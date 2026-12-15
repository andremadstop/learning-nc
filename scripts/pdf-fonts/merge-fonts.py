#!/usr/bin/env python3
"""Merge the report font of the notice PDF from several TrueType fonts (scripts/build-pdf-fonts.sh).

Usage: merge-fonts.py <out.ttf> <family name> <font> [<font> ...]

The PDF library draws a text cell in one font and has no per-glyph fallback, so a cell with a
Latin, Arabic and Chinese part needs one font that has all of them. The first font wins for a
character that several fonts have. Each source is scaled to 1000 units per em, its hinting and
layout tables are dropped (the library shapes Arabic itself with the presentation forms and uses
cmap, glyf and hmtx only), then the fonts are merged and renamed: a modified font must not carry
the names of its sources.
"""
import sys

from fontTools import subset
from fontTools.merge import Merger, Options as MergeOptions
from fontTools.ttLib import TTFont
from fontTools.ttLib.scaleUpem import scale_upem

DROP = ['GSUB', 'GPOS', 'GDEF', 'kern', 'MATH', 'vhea', 'vmtx', 'DSIG', 'FFTM', 'morx', 'feat']


def prepared(path: str, index: int) -> str:
    font = TTFont(path)
    if 'glyf' not in font:
        sys.exit(f'{path}: no TrueType outlines (glyf); the PDF library needs them')
    if font['head'].unitsPerEm != 1000:
        scale_upem(font, 1000)
    opts = subset.Options()
    opts.hinting = False
    opts.layout_features = []
    opts.drop_tables += DROP
    opts.name_IDs = ['*']
    opts.notdef_outline = True
    opts.glyph_names = False
    subsetter = subset.Subsetter(opts)
    subsetter.populate(unicodes=font.getBestCmap().keys())
    subsetter.subset(font)
    out = f'/tmp/merge-source-{index}.ttf'
    font.save(out)
    return out


def main() -> None:
    if len(sys.argv) < 4:
        sys.exit(__doc__)
    out, family, sources = sys.argv[1], sys.argv[2], sys.argv[3:]
    merged = Merger(options=MergeOptions(drop_tables=DROP)).merge([prepared(p, i) for i, p in enumerate(sources)])
    name = merged['name']
    for record in list(name.names):
        if record.nameID in (1, 3, 4, 6, 16, 17, 21, 22):
            name.removeNames(nameID=record.nameID)
    for name_id, value in ((1, family), (2, 'Regular'), (3, family + '-Regular'), (4, family), (6, family)):
        name.setName(value, name_id, 3, 1, 0x409)
    merged.save(out)
    cmap = merged.getBestCmap()
    print(f'merge-fonts: {len(merged.getGlyphOrder())} glyphs, {len(cmap)} characters')
    for label, char in (('Latin A', 0x41), ('Cyrillic', 0x0416), ('Arabic', 0xFE8D), ('Arabic ligature', 0xFDF2), ('Han', 0x5F20)):
        if char not in cmap:
            sys.exit(f'merge-fonts: {label} (U+{char:04X}) is missing')


if __name__ == '__main__':
    main()
