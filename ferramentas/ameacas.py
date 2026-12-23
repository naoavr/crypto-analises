#!/usr/bin/env python3
"""Gera data/ameacas.tsv.gz e data/ofac.tsv a partir das fontes originais.
Uso: ameacas.py PASTA_FONTES PASTA_TAGPACKS  (sdn.csv, com.csv = sdn_comments.csv, rw.json = export do Ransomwhere, bybit.html, fbi23.html, stake.txt)"""
import csv,re,json,gzip,sys,os,glob,hashlib,collections,yaml
S,TP=sys.argv[1:3];D=os.path.join(os.path.dirname(os.path.abspath(__file__)),'..','data')
B58='123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz'
def valido(a):
    if re.fullmatch('0x[0-9a-f]{40}',a):return 'evm'
    if re.fullmatch('[13][1-9A-HJ-NP-Za-km-z]{24,34}',a):
        n=0
        for c in a:n=n*58+B58.index(c)
        b=n.to_bytes(25,'big') if n<1<<200 else b''
        return 'btc' if b and hashlib.sha256(hashlib.sha256(b[:21]).digest()).digest()[:4]==b[21:] else None
    if re.fullmatch('bc1[ac-hj-np-z02-9]{11,87}',a):
        d=['qpzry9x8gf2tvdw0s3jn54khce6mua7l'.index(c) for c in a[3:]];k=1
        for v in [3,3,0,2,3]+d:
            t=k>>25;k=(k&0x1ffffff)<<5^v
            for i,g in enumerate((0x3b6a57b2,0x26508e6d,0x1ea119fa,0x3d4233dd,0x2a1462b3)):k^=g if t>>i&1 else 0
        return 'btc' if k==(1 if d[0]==0 else 0x2bc830a3) else None
norm=lambda a:a.lower() if a.lower().startswith(('0x','bc1')) else a
# ---- OFAC, com nomes. As observações longas continuam no segundo ficheiro, por vezes a meio de um endereço.
com=collections.defaultdict(str)
for r in csv.reader(open(f'{S}/com.csv',encoding='latin-1')):
    if len(r)>1:com[r[0]]+=r[1]
of={}
for r in csv.reader(open(f'{S}/sdn.csv',encoding='latin-1')):
    if len(r)<12:continue
    for m in re.finditer(r'Digital Currency Address - ([A-Z0-9]+) ([A-Za-z0-9:]+)',r[11]+com[r[0]]):
        a=norm(m[2]);of.setdefault(a,[set(),r[1]]);of[a][0].add(m[1])
antes={l.split('\t')[0] for l in open(f'{D}/ofac.tsv')}
print('OFAC',len(of),'novos',len(set(of)-antes),'saíram',sorted(antes-set(of))[:20])
open(f'{D}/ofac.tsv','w').write(''.join(f'{a}\t{",".join(sorted(x))}\t{n}\n' for a,(x,n) in sorted(of.items())))
# ---- ameaças
R={};mau=0
def junta(a,nome,grupo,cat,fonte,data,forca=False):
    global mau
    a=norm(a);f=valido(a)
    if not f:mau+=1;return
    if forca or (f,a) not in R:R[f,a]=[nome,grupo,cat,fonte,data or '']
DPRK='Lazarus / TraderTraitor (Coreia do Norte)'
RX=r'\b(0x[0-9a-fA-F]{40}|bc1[a-z0-9]{20,70}|[13][1-9A-HJ-NP-Za-km-z]{25,34})\b'
F='https://www.fbi.gov/news/press-releases/'
for f,n,u,d in(('bybit.html','roubo à Bybit, 2025','https://www.ic3.gov/PSA/2025/PSA250226','2025-02-26'),('fbi23.html','Alphapo, CoinsPaid e Atomic Wallet, 2023',F+'fbi-identifies-cryptocurrency-funds-stolen-by-dprk','2023-08-22'),
    ('stake.txt','roubo à Stake.com, 2023',F+'fbi-identifies-lazarus-group-cyber-actors-as-responsible-for-theft-of-41-million-from-stakecom','2023-09-06')):
    x=set(re.findall(RX,open(f'{S}/{f}').read()));print(n,len(x))
    for a in x:junta(a,'Lazarus: '+n,DPRK,'hackers',u,d)
G=[(r'lazarus',DPRK,'hackers'),(r'ronin.*exploit',DPRK,'hackers'),(r'tornado|vtorn|\btorn\b|gitcoin','Tornado Cash','mixer'),(r'samourai','Samourai Wallet (CoinJoin)','mixer'),(r'wasabi','Wasabi Wallet (CoinJoin)','mixer'),(r'sudoku','Sudoku Wallet (CoinJoin)','mixer'),
 (r'wannacry','WannaCry',0),(r'lockbit','LockBit',0),(r'netwalker','NetWalker',0),(r'revil|sodinokibi','REvil / Sodinokibi',0),(r'samsam','SamSam',0),(r'jigsaw','JigSaw',0),(r'cryptconsole','CryptConsole',0),(r'^globe(v\d)?$','Globe',0),(r'dma ?locker','DMALocker',0),(r'cryptotorlocker','CryptoTorLocker',0),(r'unlabeled|unknown ransomware','Ransomware não identificado',0),
 (r'blender\.io','Blender.io','mixer'),(r'sinbad','Sinbad','mixer'),(r'helix','Helix','mixer'),(r'bitcoin ?fog','Bitcoin Fog','mixer'),(r'upbit','Roubo à Upbit, 2019',0),(r'bitfinex hack','Roubo à Bitfinex',0),(r'binance hack','Roubo à Binance, 2019',0),(r'al-qaeda','Al-Qaeda',0),(r'sextortion','Extorsão sexual por email',0)]
def grupo(n,c):
    for p,g,k in G:
        if re.search(p,n,re.I):return g,k or c
    return n,c
for x in json.load(open(f'{S}/rw.json'))['result']:
    g,c=grupo(x['family'],'ransomware');junta(x['address'],g,g,c,'https://ransomwhe.re',x['createdAt'][:10])
lm={}
for f in glob.glob(f'{TP}/packs/**/*.yaml',recursive=True):
    m=re.search(r'^lastmod: *(\d{4}-\d\d-\d\d)',open(f).read(3000),re.M)
    u=re.search(r'^source: *(\S+)',open(f).read(3000),re.M)
    if m and u:lm[u[1]]=m[1]
for l in gzip.open(f'{D}/etiquetas.tsv.gz'):
    f,a,n,c,u,_=l.decode().rstrip('\n').split('\t')
    if re.search(r'lazarus',n,re.I) and c=='sancao_hist' or c in('mixer','ransomware','roubo','terrorismo'):
        if re.search(r'sideshift',n,re.I):c,g='servico','';continue
        n=n.strip() or 'Roubo não identificado';g,c2=grupo(n,c)
        if (g,c2)!=(n,c) or u in lm:junta(a,n,g,c2,u,lm.get(u,''))
with gzip.GzipFile(f'{D}/ameacas.tsv.gz','wb',9,mtime=0) as o:
    for (f,a),v in sorted(R.items(),key=lambda x:(x[1][2],x[1][1],x[0])):o.write('\t'.join([f,a]+v).encode()+b'\n')
print('ameaças',len(R),'inválidos',mau,collections.Counter(v[2] for v in R.values()));print(collections.Counter(v[1] for v in R.values()).most_common(45))
