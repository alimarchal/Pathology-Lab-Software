import sys
from fontTools.ttLib import TTFont
from fontTools.ttLib.tables import otTables as ot
src,dst=sys.argv[1],sys.argv[2]
f=TTFont(src)
conv=dropped=0
def real_of(lk,st): return st.ExtSubTable if lk.LookupType in (7,9) else st
for tag in ('GSUB','GPOS'):
    if tag not in f or not f[tag].table.LookupList: continue
    ctx,chain=(5,6) if tag=='GSUB' else (7,8)
    for lk in f[tag].table.LookupList.Lookup:
        ext = lk.LookupType in (7,9)
        reals=[real_of(lk,st) for st in lk.SubTable]
        types={r.LookupType for r in reals}
        if ctx not in types: continue
        if tag=='GPOS':
            # contextual positioning crashes mPDF's GPOS engine on some fonts: such a lookup is dropped (kerning, mark attachment stay)
            lk.SubTable=[]; dropped+=len(reals)
        elif all(getattr(r,'Format',0)==3 for r in reals):
            # contextual format 3 == chaining format 3 with empty backtrack/lookahead (mPDF supports chaining 3 but not contextual 3)
            for st,r in zip(lk.SubTable,reals):
                c=ot.ChainContextSubst() if tag=='GSUB' else ot.ChainContextPos()
                c.Format=3; c.BacktrackGlyphCount=0; c.BacktrackCoverage=[]
                c.InputGlyphCount=r.GlyphCount; c.InputCoverage=r.Coverage
                c.LookAheadGlyphCount=0; c.LookAheadCoverage=[]
                recs=r.SubstLookupRecord if tag=='GSUB' else r.PosLookupRecord
                if tag=='GSUB': c.SubstCount=len(recs); c.SubstLookupRecord=recs
                else: c.PosCount=len(recs); c.PosLookupRecord=recs
                if ext: st.ExtSubTable=c; st.ExtensionLookupType=chain
            if not ext: lk.SubTable=[ (lambda: None)() ]  # placeholder replaced below
            if not ext:
                new=[]
                for r in reals:
                    c=ot.ChainContextSubst() if tag=='GSUB' else ot.ChainContextPos()
                    c.Format=3; c.BacktrackGlyphCount=0; c.BacktrackCoverage=[]
                    c.InputGlyphCount=r.GlyphCount; c.InputCoverage=r.Coverage
                    c.LookAheadGlyphCount=0; c.LookAheadCoverage=[]
                    recs=r.SubstLookupRecord if tag=='GSUB' else r.PosLookupRecord
                    if tag=='GSUB': c.SubstCount=len(recs); c.SubstLookupRecord=recs
                    else: c.PosCount=len(recs); c.PosLookupRecord=recs
                    new.append(c)
                lk.SubTable=new
            lk.LookupType = lk.LookupType if ext else chain
            conv+=len(reals)
        else:
            keep=[st for st,r in zip(lk.SubTable,reals) if not (r.LookupType==ctx and getattr(r,'Format',0)==3)]
            dropped+=len(lk.SubTable)-len(keep)
            lk.SubTable=keep
        lk.SubTableCount=len(lk.SubTable)
        if not lk.SubTable:
            cm=f.getBestCmap()
            if tag=='GSUB':
                d=ot.SingleSubst(); d.Format=2; d.mapping={cm[0x20]:cm[0x20]}
            else:
                d=ot.SinglePos(); d.Format=1; d.ValueFormat=0; d.Value=None
                d.Coverage=ot.Coverage(); d.Coverage.glyphs=[cm[0x20]]
            lk.LookupType=1; lk.LookupFlag=0; lk.SubTable=[d]; lk.SubTableCount=1
for tag in ('GSUB','GPOS'):
    if tag in f and f[tag].table.LookupList:
        for lk in f[tag].table.LookupList.Lookup:
            if lk.LookupFlag & 0x10: lk.LookupFlag &= ~0x10
            lk.MarkFilteringSet=None
if 'GDEF' in f and hasattr(f['GDEF'].table,'MarkGlyphSetsDef'):
    f['GDEF'].table.MarkGlyphSetsDef=None
    f['GDEF'].table.Version=0x00010000
print(src.split('/')[-1],'converted',conv,'dropped',dropped)
f.save(dst)
