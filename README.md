# Avtomatik ovozli qo‘ng‘iroq tizimi — o‘rnatish qo‘llanmasi

Vue (veb) → Laravel API + MySQL → Asterisk (AMI orqali) → SIP trunk → provayder.

Bu qo‘llanma **yangi Ubuntu 24.04 server**ga noldan o‘rnatish uchun. Bo‘limlarni **ketma-ket** bajaring, har bo‘lim oxirida tekshirish bor. Tartib:

1. Ubuntu tayyorlash
2. Asterisk o‘rnatish va sozlash (serverning o‘zida, podda emas)
3. k3s o‘rnatish
4. Kubernetes yamllarini yaratish
5. Podlarni ishga tushirish (MySQL, Laravel, listener, Reverb, Vue)
6. Birinchi sozlash va tekshirish
7. Xavfsizlik devori (ufw) va portlar (bir yoki ikki tarmoq)
8. Provayder tarmog‘iga ulanish va trunk
9. Yangi versiyani chiqarish
10. Muammolar

## Umumiy sxema

```
Brauzer ──80──► Traefik (k3s ingress)
                 ├─ /      → vue-service      (nginx, statik Vue)
                 ├─ /api   → laravel-service  (:8000)
                 └─ /app   → reverb-service   (:8080, WebSocket)

Laravel pod ──AMI :5038──► Asterisk (server hosti)
Asterisk ──SIP :5060 + RTP 10000-20000/udp──► Provayder
```

| Nima | Qayerda ishlaydi |
|---|---|
| Asterisk | Ubuntu hostida (systemd), podda emas |
| MySQL, Laravel, listener, Reverb, Vue | k3s podlarida, namespace `avtosip` |
| SIP trunk fayli | Laravel yozadi → `/etc/asterisk/laravel/pjsip_trunks.conf` |
| Audio fayllar | Laravel yozadi → `/var/lib/asterisk/sounds/campaign/` |

Podlar hostning ikki papkasini `hostPath` orqali ko‘radi. **Papkalar podlardan oldin mavjud bo‘lishi shart**, aks holda pod ishga tushmaydi.

---

## 1. Ubuntu tayyorlash

```bash
sudo apt update && sudo apt -y upgrade
sudo timedatectl set-timezone Asia/Tashkent
sudo apt -y install curl git openssl
```

Serverga **o‘zgarmas (statik) IP** bering (router DHCP rezervi yoki netplan). Laravel Asterisk'ni shu IP orqali topadi, IP o‘zgarsa hammasi uziladi.

Server IP sini o‘zgaruvchiga olib qo‘ying (keyingi qadamlarda ishlatiladi):

```bash
SERVER_IP=$(hostname -I | awk '{print $1}'); echo $SERVER_IP
```

---

## 2. Asterisk

### 2.1 O‘rnatish

```bash
sudo apt -y install asterisk
asterisk -V            # Ubuntu 24.04 da 20.6.x bo‘lishi kerak
sudo systemctl enable --now asterisk
```

### 2.2 Papkalar (podlar shularni ulaydi)

```bash
sudo mkdir -p /etc/asterisk/laravel /var/lib/asterisk/sounds/campaign
sudo chown asterisk:asterisk /etc/asterisk/laravel /var/lib/asterisk/sounds/campaign
sudo chmod 755 /etc/asterisk/laravel /var/lib/asterisk/sounds/campaign
```

Laravel (pod ichida root sifatida) bu papkalarga fayl yozadi, Asterisk esa ularni o‘qiydi. Fayllar `644` bo‘ladi, shuning uchun `777` kerak emas.

### 2.3 `manager.conf` (AMI — Laravel shu orqali qo‘ng‘iroq boshlaydi)

Parolni avtomatik yaratamiz va ekranga chiqaramiz:

```bash
AMI_PASS=$(openssl rand -hex 12); echo "AMI parol: $AMI_PASS"
sudo cp /etc/asterisk/manager.conf /etc/asterisk/manager.conf.orig

sudo tee /etc/asterisk/manager.conf >/dev/null <<EOF
[general]
enabled = yes
webenabled = no
port = 5038
bindaddr = 0.0.0.0

[laravel]
secret = $AMI_PASS
deny = 0.0.0.0/0.0.0.0
permit = 127.0.0.1/255.255.255.255
permit = 10.42.0.0/255.255.0.0
read = system,call,log,verbose,command,agent,user,config,dtmf,reporting
write = system,originate,config

#include "manager.d/*.conf"
EOF
```

- `permit = 10.42.0.0/255.255.0.0` — k3s podlari tarmog‘i. Laravel podi Asterisk'ka shu manzildan ulanadi.
- Kompyuteringizdan (dasturlash paytida) ulanmoqchi bo‘lsangiz, o‘sha kompyuter IP sini alohida `permit = IP/255.255.255.255` qatori bilan qo‘shing. Productionda kerak emas.
- `bindaddr = 0.0.0.0` qoldirildi, internetdan himoya ufw bilan qilinadi (7-bo‘lim).

### 2.4 `pjsip.conf` (transport + trunklar fayliga havola)

```bash
sudo cp /etc/asterisk/pjsip.conf /etc/asterisk/pjsip.conf.orig

sudo tee /etc/asterisk/pjsip.conf >/dev/null <<'EOF'
[transport-udp]
type=transport
protocol=udp
bind=0.0.0.0:5060

; Laravel yaratadigan trunklar shu faylda
#tryinclude laravel/pjsip_trunks.conf
EOF
```

Asterisk **internetga NAT orqasidan** chiqsa, transportga qo‘shimcha qatorlar kerak, 8-bo‘limga qarang.

### 2.5 `rtp.conf` (ovoz portlari)

```bash
sudo tee /etc/asterisk/rtp.conf >/dev/null <<'EOF'
[general]
rtpstart=10000
rtpend=20000
EOF
```

Shu diapazon ufw da ochiladi (7-bo‘lim). **Yopiq bo‘lsa, qo‘ng‘iroq o‘tadi, lekin ovoz eshitilmaydi.**

### 2.6 `extensions_campaign.conf` (qo‘ng‘iroq ko‘tarilganda audio ijrosi)

```bash
sudo tee /etc/asterisk/extensions_campaign.conf >/dev/null <<'EOF'
[campaign-playback]
; Laravel Originate bilan shu kontekstga yuboradi.
; O‘zgaruvchilar: RECIPIENT_ID, ATTEMPT, AUDIO_FILE (masalan campaign/xxxx-uuid)
exten => s,1,NoOp(campaign call recipient=${RECIPIENT_ID} attempt=${ATTEMPT})
 same => n,Set(PLAYED=0)
 same => n,Answer()
 same => n,Wait(1)
 same => n,Playback(/var/lib/asterisk/sounds/${AUDIO_FILE})
 same => n,GotoIf($["${PLAYBACKSTATUS}" != "SUCCESS"]?end)
 same => n,Set(PLAYED=1)
 same => n(end),Wait(1)
 same => n,Hangup()

; Qo‘ng‘iroq tugaganda Laravel ga xabar beradi (PLAYED=1: audio oxirigacha eshitilgan)
exten => h,1,UserEvent(CampaignCallEnd,RecipientID: ${RECIPIENT_ID},Attempt: ${ATTEMPT},Played: ${PLAYED})

[campaign-reject]
; Provayderdan kelgan kiruvchi qo‘ng‘iroqlar rad etiladi (toll fraud himoyasi)
exten => _.,1,Hangup(21)
EOF
```

`Playback` yo‘li **to‘liq** (`/var/lib/asterisk/...`) bo‘lishi shart. Ubuntu'da nisbiy yo‘l topilmaydi va qo‘ng‘iroq 1 soniyada uziladi.

`extensions.conf` ga ulash (bir marta):

```bash
grep -q 'extensions_campaign.conf' /etc/asterisk/extensions.conf || \
  echo '#include extensions_campaign.conf' | sudo tee -a /etc/asterisk/extensions.conf
```

### 2.7 Qayta yuklash va tekshirish

```bash
sudo systemctl restart asterisk
sudo asterisk -rx "manager show users"            # laravel ko‘rinishi kerak
sudo asterisk -rx "dialplan show campaign-playback"
sudo asterisk -rx "pjsip show transports"         # transport-udp
sudo ss -lntup | grep -E '5038|5060'
```

---

## 3. k3s

```bash
curl -sfL https://get.k3s.io | sh -
sudo systemctl enable k3s       # odatda avtomatik
```

`kubectl` ni oddiy foydalanuvchi sifatida ishlatish:

```bash
mkdir -p ~/.kube
sudo cp /etc/rancher/k3s/k3s.yaml ~/.kube/config
sudo chown $USER:$USER ~/.kube/config
echo 'export KUBECONFIG=$HOME/.kube/config' >> ~/.bashrc
export KUBECONFIG=$HOME/.kube/config

kubectl get nodes               # STATUS = Ready (1 daqiqagacha kuting)
kubectl -n kube-system get pods # traefik Running bo‘lishi kerak
```

---

## 4. Kubernetes yamllarini yaratish

Hamma yaml fayllar shu repozitoriyadagi [`deploy/k8s/`](deploy/k8s) papkasida turadi. Ularni serverga **qo‘lda** nusxalaymiz (butun kodni yuklab olish shart emas, dastur tayyor rasm ko‘rinishida GitHub'dan tortiladi).

### 4.1 Papkalarni yaratish

```bash
mkdir -p ~/k3s/siptrunk/{laravel,mysql,vue}
cd ~/k3s/siptrunk
```

Oxirida shunday tuzilma bo‘lishi kerak:

```
~/k3s/siptrunk/
├── ingress.yaml
├── laravel/
│   ├── laravel-deployment.yaml     (ConfigMap + laravel + listener + service)
│   └── reverb-deployment.yaml      (Reverb WebSocket)
├── mysql/
│   └── mysql-deployment.yaml       (PVC + MySQL + service)
└── vue/
    └── vue-deployment.yaml         (Vue + service)
```

### 4.2 Fayllarni nusxalash (5 ta)

Har bir fayl uchun:

1. GitHub'da `deploy/k8s/...` ichidagi faylni oching va **Raw** tugmasini bosing, hamma matnni nusxalang.
2. Serverda faylni oching: `nano ingress.yaml`
3. Nusxalangan matnni joylang (SSH oynasida o‘ng tugma yoki `Shift+Insert`).
4. Saqlang: `Ctrl+O`, `Enter`, so‘ng `Ctrl+X`.

```bash
nano ingress.yaml
nano laravel/laravel-deployment.yaml
nano laravel/reverb-deployment.yaml
nano mysql/mysql-deployment.yaml
nano vue/vue-deployment.yaml
```

YAML da **bo‘sh joylar (probel) muhim**, tab ishlamaydi. Nusxalashda qatorlar siljib ketmaganini tekshirish uchun har fayldan keyin:

```bash
kubectl apply --dry-run=client -f ingress.yaml
```

(boshqa fayllar uchun ham xuddi shunday). Xato bo‘lmasa, `... created (dry run)` chiqadi. Hech narsa o‘rnatilmaydi, faqat tekshiriladi.

### 4.3 `ASTERISK_AMI_HOST` ga shu serverning IP sini yozish

```bash
echo $SERVER_IP                         # 1-bo‘limda olgan IP
nano laravel/laravel-deployment.yaml
```

Faylda `ASTERISK_AMI_HOST` qatorini toping (`Ctrl+W`, so‘ng yozing, `Enter`) va qo‘shtirnoq ichiga **shu serverning IP sini** yozing:

```yaml
  ASTERISK_AMI_HOST: "192.168.1.155"     # <- o‘zingizning IP
```

Server **ikki interfeysli** bo‘lsa (8.1), bu yerga provayder tarmog‘idagi IP ni emas, **ichki (boshqaruv) interfeys IP sini** yozing (masalan `192.168.56.155`): u provayder tarmog‘iga bog‘liq emas, shuning uchun o‘zgarmaydi.

Xohlasangiz `APP_URL` ni ham `http://SERVER_IP` ga o‘zgartiring. Tekshirish: `grep ASTERISK_AMI_HOST laravel/laravel-deployment.yaml`

### 4.4 Rasm (image) teglarini qo‘lda yozish

Rasm tegi har safar yangi yig‘ilganda o‘zgaradi (`v1.0.N`). Eng so‘nggi tegni GitHub → **Packages** (yoki **Actions**) dan oling va `image:` qatorlariga qo‘lda yozing. Jami 4 joy:

| Fayl | Nechta joy | Rasm |
|---|---|---|
| `laravel/laravel-deployment.yaml` | 2 ta (`laravel` va `listener`) | `ghcr.io/ccode-php/laravelsip13:v1.0.N` |
| `laravel/reverb-deployment.yaml` | 1 ta | `ghcr.io/ccode-php/laravelsip13:v1.0.N` |
| `vue/vue-deployment.yaml` | 1 ta | `ghcr.io/ccode-php/vuesip:v1.0.N` |

Laravel rasmi uchta joyda **bir xil teg** bo‘lishi shart. Vue repozitoriyasining teg raqami boshqa bo‘ladi, o‘z raqamini yozing. Tekshirish:

```bash
grep -rn "image:" laravel vue
```

**Rasmlar private bo‘lsa**, k3s ularni tortolmaydi (`ErrImagePull`). Ikki yo‘l:

- GitHub → Packages → rasm → Package settings → *Change visibility → Public* (eng oson), yoki
- Pull secret yarating (PAT: faqat `read:packages`) va har Deployment'ning `spec.template.spec` qismiga `imagePullSecrets: [{name: ghcr}]` qo‘shing:

  ```bash
  kubectl -n avtosip create secret docker-registry ghcr \
    --docker-server=ghcr.io --docker-username=GITHUB_LOGIN --docker-password=PAT
  ```

---

## 5. Podlarni ishga tushirish

### 5.1 Namespace va Secret

Secret larni GitHub'ga **yozmang**, klasterda qo‘lda yaratamiz. AMI paroli `manager.conf` dagi bilan **bir xil** bo‘lishi shart, shuning uchun uni o‘sha fayldan olamiz:

```bash
kubectl create namespace avtosip

AMI_PASS=$(sudo awk -F' *= *' '/^secret/{print $2}' /etc/asterisk/manager.conf)
DB_PASS=$(openssl rand -hex 16)
echo "MySQL parol (saqlab qo‘ying): $DB_PASS"

kubectl -n avtosip create secret generic laravel-secret \
  --from-literal=APP_KEY="base64:$(openssl rand -base64 32)" \
  --from-literal=DB_PASSWORD="$DB_PASS" \
  --from-literal=ASTERISK_AMI_SECRET="$AMI_PASS" \
  --from-literal=REVERB_APP_SECRET="$(openssl rand -hex 24)"

kubectl -n avtosip get secret laravel-secret
```

Parollarni o‘zingiz o‘ylab topmaysiz, `openssl rand` o‘zi yaratadi:

- `AMI_PASS` 2.3-bo‘limda yaratilib `manager.conf` ga yoziladi, bu yerda esa o‘sha fayldan o‘qib Secret'ga qo‘yiladi, shuning uchun ikkalasi doim bir xil.
- `DB_PASS` shu yerda yaratiladi va faqat Secret'ga yoziladi. MySQL ham, Laravel ham parolni shu Secret'dan oladi. Keyin ko‘rish kerak bo‘lsa: `kubectl -n avtosip get secret laravel-secret -o jsonpath='{.data.DB_PASSWORD}' | base64 -d; echo`
- **Muhim:** MySQL `MYSQL_ROOT_PASSWORD` ni faqat **birinchi marta** (baza diski bo‘sh paytida) o‘qiydi va parolning *xesh*ini diskka yozadi (parolning o‘zini emas). Keyin Secret'dagi `DB_PASSWORD` ni o‘zgartirsangiz, MySQL eski parolda qoladi va Laravel unga kira olmaydi. Parolni almashtirish tartibi 11-bo‘limda.

Secret ichidagi to‘rt kalit: `APP_KEY`, `DB_PASSWORD` (MySQL root paroli ham shu), `ASTERISK_AMI_SECRET`, `REVERB_APP_SECRET`.

> Keyingi `apply` da `namespace/avtosip` haqida *"missing the kubectl.kubernetes.io/last-applied-configuration annotation"* ogohlantirishi chiqsa, bu normal, e'tibor bermang.

### 5.2 Yamllarni qo‘llash (tartib muhim)

```bash
cd ~/k3s/siptrunk

# 1) MySQL (PVC + Deployment + Service)
kubectl apply -f mysql/mysql-deployment.yaml
kubectl -n avtosip rollout status deploy/mysql --timeout=180s

# 2) Laravel: ConfigMap, laravel, listener, laravel-service
kubectl apply -f laravel/laravel-deployment.yaml

# 3) Reverb (WebSocket)
kubectl apply -f laravel/reverb-deployment.yaml

# 4) Vue
kubectl apply -f vue/vue-deployment.yaml

# 5) Ingress
kubectl apply -f ingress.yaml

kubectl -n avtosip get pods
```

Kutiladigan holat, 5 ta pod hammasi `Running`:

```
laravel-...            1/1 Running
laravel-listener-...   1/1 Running
mysql-...              1/1 Running
reverb-...             1/1 Running
vue-frontend-...       1/1 Running
```

MySQL birinchi ishga tushganda 1 daqiqagacha vaqt oladi. `listener` bu paytda bir-ikki marta qayta ishga tushishi mumkin, bu normal.

### 5.3 Bazani yaratish (migratsiya)

```bash
kubectl -n avtosip exec deploy/laravel -- php artisan migrate --force
```

(`migrate:fresh --force` **hamma ma'lumotni o‘chiradi**, faqat bazani noldan boshlash kerak bo‘lganda ishlating.)

---

## 6. Tekshirish

```bash
# 1. Veb ochiladimi
curl -sI http://localhost/ | head -1                 # HTTP/1.1 200 OK

# 2. Laravel AMI ga ulana oladimi (listener logi)
kubectl -n avtosip logs deploy/laravel-listener --tail=20

# 3. Reverb
kubectl -n avtosip logs deploy/reverb --tail=5       # "Starting server on 0.0.0.0:8080"
```

Brauzerda `http://SERVER_IP/` ni oching. Keyin:

1. **SIP Trunk** yarating (provayder ma'lumotlari bilan).
2. Serverda trunk yozilganini tekshiring:
   ```bash
   cat /etc/asterisk/laravel/pjsip_trunks.conf
   sudo asterisk -rx "pjsip show endpoints"
   ```
3. Audio yuklang (fayl `/var/lib/asterisk/sounds/campaign/` ga `.wav` bo‘lib tushadi).
4. Abonent qo‘shing va kampaniya yarating. Avval **o‘zingizning raqamingiz** bilan sinab ko‘ring.

Jonli kuzatish: `sudo asterisk -rvvv`.

---

## 7. ufw va portlar

> Hammasi ishlab bo‘lgandan **keyin** yoqamiz. Shunda nimadir ishlamay qolsa, sababi ufw ekani aniq bo‘ladi.
> **Birinchi bo‘lib 22 (SSH) ni oching**, aks holda serverdan chiqib ketasiz.

Avval server nechta tarmoqda ekanini aniqlang:

```bash
ip -br a
```

- **Bitta tarmoq** (provayder va boshqaruv bir kabelda): 7.1.
- **Ikki tarmoq** (masalan VirtualBox: provayder tarmog‘i + ichki boshqaruv tarmog‘i): 7.2. Xavfsizroq, ishlab chiqarish uchun shuni tavsiya qilamiz.

| Port | Protokol | Nima uchun | Kimga ochiladi |
|---|---|---|---|
| 22 | TCP | SSH | boshqaruv tarmog‘i (yoki faqat sizning IP) |
| 80 | TCP | Veb (Traefik) | boshqaruv tarmog‘i |
| 443 | TCP | HTTPS (keyinchalik sertifikat qo‘ysangiz) | boshqaruv tarmog‘i |
| 5060 | UDP | SIP (signalizatsiya) | **faqat provayder IP** |
| **10000–20000** | **UDP** | **RTP, ya'ni ovoz** (kiruvchi tomoni) | **faqat provayder tarmog‘i** (masalan `10.25.0.0/16`); chiquvchi ovoz uchun qoida kerak emas |
| 5038 | TCP | AMI | **faqat k3s podlari** (pod tarmog‘i qoidasi ichiga kiradi) |
| 6443 | TCP | k3s API | faqat boshqa kompyuterdan `kubectl` kerak bo‘lsa |
| 3306, 8000, 8080 | — | MySQL, Laravel, Reverb | **ochilmaydi**, ular faqat klaster ichida |

### 7.1 Bitta tarmoq

```bash
sudo ufw default deny incoming
sudo ufw default allow outgoing

sudo ufw allow 22/tcp
sudo ufw allow 80/tcp
sudo ufw allow 443/tcp

# k3s ichki trafigi (podlar -> host: AMI :5038 shu qoidaga kiradi)
sudo ufw allow from 10.42.0.0/16        # podlar
sudo ufw allow from 10.43.0.0/16        # servislar

# Provayder bilan (PROVAYDER_IP ni almashtiring)
sudo ufw allow from PROVAYDER_IP to any port 5060 proto udp
sudo ufw allow from PROVAYDER_IP to any port 10000:20000 proto udp

sudo ufw enable
sudo ufw status verbose
```

> **Sinov:** boshqa kompyuterdan `http://SERVER_IP/` ochilishini tekshiring. Faqat serverning o‘zida ochilib, tashqaridan ochilmasa, ufw podlar yo‘nalishini to‘sgan. Yechim: `sudo ufw default allow routed`.
> Podlar rasm tortolmasa yoki internetga chiqolmasa ham shu qoida yordam beradi.

### 7.2 Ikki tarmoq (qoidalar interfeysga bog‘lanadi)

Misol: `enp0s3` — provayder tarmog‘i (`10.25.2.101`), `enp0s8` — ichki boshqaruv tarmog‘i (`192.168.56.155`; brauzer va PuTTY shu orqali kiradi). Provayder SIP serveri `10.25.250.10`. O‘zingizning nom va IP laringizni yozing.

Asosiy qoida: **22, 80, 443 faqat ichki interfeysda ochiladi.** Provayder tarmog‘iga faqat SIP (faqat provayder SIP IP si uchun) va ovoz portlari (provayder tarmog‘i uchun) ochiladi.

> **Ovoz haqida:** xabarni biz o‘ynatamiz, ya’ni RTP bizdan chiqadi. ufw faqat **kiruvchi** paketlarni nazorat qiladi, chiquvchilari `default allow outgoing` bilan ruxsat etilgan, shuning uchun bizdan ketayotgan ovoz uchun qoida kerak emas. Lekin RTP ikki tomonlama: provayder ham bizga paket yuboradi, ba’zan SIP serverdan boshqa IP dan. Shuning uchun 10000–20000 kiruvchi qoidasi SIP IP siga emas, butun provayder tarmog‘iga ochiladi (tarmoq yopiq bo‘lgani uchun xavfsiz).

> Qoidalar qaytadan quriladi (`reset`). SSH ulanishingiz ichki interfeys orqali bo‘lsa uzilmaydi, lekin ehtiyot uchun VirtualBox oynasidagi konsolni ochiq tuting. Buyruqlarni **bitta blok qilib** joylashtiring.

```bash
PROV_IF=enp0s3          # provayder tarmog‘iga qaragan interfeys
LAN_IF=enp0s8           # ichki (boshqaruv) interfeys
PROV_IP=10.25.250.10    # provayder SIP serveri
PROV_NET=10.25.0.0/16   # provayder tarmog‘i (SIP server va ovoz serverlari shu ichida)

sudo ufw --force reset
sudo ufw default deny incoming
sudo ufw default allow outgoing
sudo ufw default allow routed

# k3s (veb) provayder tarmog‘idan ko‘rinmasin. Birinchi qoida bo‘lishi shart.
sudo ufw route insert 1 deny in on $PROV_IF

# Boshqaruv tarmog‘idan: SSH va veb
sudo ufw allow in on $LAN_IF to any port 22 proto tcp
sudo ufw allow in on $LAN_IF to any port 80 proto tcp
sudo ufw allow in on $LAN_IF to any port 443 proto tcp

# k3s ichki trafigi (podlar -> host: AMI :5038 shu qoidaga kiradi)
sudo ufw allow from 10.42.0.0/16
sudo ufw allow from 10.43.0.0/16

# Provayder: faqat provayder interfeysida.
# SIP faqat provayder serveridan, ovoz (RTP) butun provayder tarmog‘idan.
sudo ufw allow in on $PROV_IF from $PROV_IP to any port 5060 proto udp
sudo ufw allow in on $PROV_IF from $PROV_NET to any port 10000:20000 proto udp

sudo ufw enable
sudo ufw status numbered
```

Nega `route insert 1 deny in on $PROV_IF`: k3s 80/443 portlarini NAT orqali pod ga yo‘naltiradi, bu yo‘l oddiy `allow in` qoidalarini chetlab o‘tadi. Shu sababli 22/80/443 ni interfeysga bog‘lashning o‘zi yetmaydi, veb provayder tarmog‘iga ochilib qolishi mumkin. Bu qoida k3s ga **kiruvchi** yangi ulanishlarni provayder interfeysida to‘sadi. Mavjud ulanishlarning javoblari va SIP/RTP (Asterisk to‘g‘ridan-to‘g‘ri hostda) ta’sirlanmaydi.

**Tekshirish:**

- Boshqaruv tarmog‘idan (masalan Windows) `http://192.168.56.155/` ochiladi, PuTTY `192.168.56.155:22` ishlaydi.
- Provayder interfeysi IP si (`10.25.2.101`) orqali veb va SSH **ochilmaydi**.
- Qo‘ng‘iroq o‘tadi va ovoz eshitiladi. Qo‘ng‘iroq paytida ovoz paketlari **ikki tomonga** ketayotganini ko‘ring:

  ```bash
  sudo tcpdump -ni enp0s3 udp portrange 10000-20000 -c 20
  ```

  Kelayotgan paketlarning manbasi `PROV_NET` dan tashqarida bo‘lsa (boshqa tarmoq), o‘sha manzil uchun ham RTP qoidasini qo‘shing.

---

## 8. Provayder tarmog‘iga ulanish va trunk

### 8.1 Provayder tarmog‘iga ulanish (L2 / optik, VirtualBox)

Provayderdan **shularni so‘rang**:

- Sizga ajratilgan **IP, mask, gateway** (masalan `10.25.2.101/24`, gateway `10.25.2.1`)
- **Marshrut**, agar bersa (masalan `10.25.0.0/16` — `10.25.2.1` orqali)
- **VLAN** bormi (port tagged yoki oddiymi)
- **SIP server IP** va port (`10.25.250.10`, `5060`), ovoz (RTP) qaysi IP lardan keladi
- **Autentifikatsiya**: IP bo‘yicha yoki login/parol
- **MAC cheklovi** bormi (VM adapterining MAC manzilini ularga bering)
- Raqam formati (`+998…`, `998…`, `0…`), codec, kanallar soni

**VirtualBox adapterlari** (Windows kompyuterda bitta LAN port bo‘lsa ham shunday ishlaydi):

| Adapter | Rejim | Vazifasi |
|---|---|---|
| 1 (`enp0s3`) | **Bridged Adapter** → provayder kabeli ulangan fizik karta | Faqat SIP va ovoz |
| 2 (`enp0s8`) | **Host-only Adapter** (`192.168.56.x`) | Windows dan veb (80) va SSH (22) |

- Windows da Bridged karta xossalarida **IPv4 ni sozlamang** (hostning o‘zi bu tarmoqda IP olmasin).
- **Internal Network** rejimini boshqaruv uchun ishlatmang: unga faqat boshqa VM lar kira oladi, Windows kira olmaydi.
- Wi-Fi orqali bridge qilmang, faqat simli karta.

**Ubuntu da provayder IP sini yozing** (`sudo nano /etc/netplan/60-provider.yaml`):

```yaml
network:
  version: 2
  ethernets:
    enp0s3:                          # provayder tarmog‘iga qaragan interfeys
      dhcp4: false
      addresses: [10.25.2.101/24]    # provayder bergan IP/mask
      routes:
        - to: 10.25.0.0/16           # provayder bergan marshrut (SIP server shu tarmoqda)
          via: 10.25.2.1             # provayder gateway i
```

```bash
sudo chmod 600 /etc/netplan/60-provider.yaml
sudo netplan apply
```

Provayder interfeysiga **default marshrut berishdan ehtiyot bo‘ling** (sababi pastda). SIP server sizning IP tarmog‘ingizda bo‘lmasa (masalan siz `172.10.254.11/24`, SIP server `172.10.2.10`), unga yetish uchun gateway orqali **marshrut shart**:

```yaml
      routes:
        - to: 172.10.2.10/32
          via: 172.10.254.1
```

Marshrut IP sini provayder bergan qiymatdan oling. Marshrut **manzilga** qaraydi, port yoki protokolga emas: bitta marshrut SIP ni ham, ovozni (RTP) ham o‘tkazadi. Faqat provayderning ovoz serveri ham marshrut qamrab olgan tarmoqda (masalan `10.25.0.0/16`) bo‘lishi kerak.

**Marshrut majburiy emas**, agar:

- provayder tarmog‘i sizniki bilan bir xil bo‘lsa (L2, bir xil subnet), yoki
- netplanda provayder gateway ini **default gateway** qilib yozgan bo‘lsangiz (`routes: - to: default`, `via: ...`). U hamma yo‘nalishni, shu jumladan SIP serverni ham qoplaydi.

Lekin default gateway provayder tarmog‘iga qaragani uchun serverning **internetga chiqishi** (apt, GitHub dan rasm tortish) ham shu tarmoq orqali ketadi. Provayder tarmog‘ida internet bo‘lmasa, yangilanish va rasm tortish ishlamay qoladi. Shuning uchun default gateway o‘rniga faqat provayder tarmog‘iga marshrut (`10.25.0.0/16`) yozish xavfsizroq. Tekshirish: `ip route` va `ip route get SIP_SERVER_IP`.

**Tekshirish:**

```bash
ip -br a
ip route get SIP_SERVER_IP            # "dev enp0s3" chiqishi kerak
ping -c3 PROVAYDER_GATEWAY
ip neigh show PROVAYDER_GATEWAY       # FAILED bo‘lsa: VLAN yoki MAC cheklovi bor
sudo tcpdump -ni enp0s3 port 5060     # qo‘ng‘iroq paytida paketlar ko‘rinadi
```

`ASTERISK_AMI_HOST` (4.3) uchun **provayder IP sini yozmang**, ichki (boshqaruv) interfeys IP sini yozing (`192.168.56.155`).

### 8.2 Trunk: IP bo‘yicha yoki login/parol bilan

Trunk veb sahifadan yaratiladi. Laravel o‘zi `/etc/asterisk/laravel/pjsip_trunks.conf` ni yozadi va PJSIP ni qayta yuklaydi. **Asterisk konfiguratsiyasiga qo‘lda hech narsa yozilmaydi.**

| Provayder talabi | Trunk formasida |
|---|---|
| **IP bo‘yicha** (login/parol yo‘q) | Host = provayder SIP IP, port = `5060`, login/parol **bo‘sh**. Laravel `[trunk-N-identify]` bo‘limini o‘zi qo‘shadi. |
| **Login/parol** | Host, port, login va parolni kiriting. Login `from_user` bilan bir xil bo‘lsin. |

IP bo‘yicha ulanishda provayder o‘z tomonida **sizning provayder tarmog‘idagi IP ngizni** (masalan `10.25.2.101`) ruxsat ro‘yxatiga qo‘shgan bo‘lishi kerak.

Tekshirish:

```bash
sudo asterisk -rx "pjsip show endpoints"
sudo asterisk -rx "pjsip show identifies"     # IP-trunk uchun: trunk-N-identify chiqishi kerak
sudo asterisk -rx "pjsip show aors"
```

- Fayl har safar trunk saqlanganda **butunlay qayta yoziladi**, shuning uchun uni qo‘lda tahrirlamang.
- Trunkdagi **kanallar soni** (`max_concurrent_calls`) ni Laravel o‘zi ushlaydi. Asterisk endpointiga ma’lumot uchun `device_state_busy_at` sifatida ham yoziladi.
- Bir xil `host` li ikkita IP-trunk bo‘lsa, `identify` da birinchisi yutadi.

### 8.3 NAT (faqat server router orqasida va provayder internetda bo‘lsa)

- **Asterisk serveri to‘g‘ridan-to‘g‘ri tashqi IP da yoki provayder bilan bir tarmoqda** (masalan FreePBX, Panasonic, yuqoridagi 8.1) bo‘lsa, qo‘shimcha hech narsa kerak emas.
- **Asterisk router (NAT) orqasida, provayder internetda** bo‘lsa, `pjsip.conf` dagi transportga qo‘shing:

  ```ini
  [transport-udp]
  type=transport
  protocol=udp
  bind=0.0.0.0:5060
  local_net=192.168.1.0/24
  external_media_address=TASHQI_IP
  external_signaling_address=TASHQI_IP
  ```

  va routerda **UDP 5060** hamda **UDP 10000–20000** portlarini Asterisk serveriga yo‘naltiring (port forwarding). Keyin: `sudo systemctl restart asterisk`.
- Provayder ro‘yxatdan o‘tishni (REGISTER) talab qilsa, hozirgi tizim buni avtomatik qilmaydi, alohida sozlash kerak.
- Raqam oldiga prefiks (masalan `0`) qo‘shish tizimda hozircha yo‘q.

---

## 9. Yangi versiyani chiqarish

1. Kodni `main` ga push qiling. GitHub Actions yangi rasm yig‘adi (`v1.0.N`, N — yig‘ish raqami).
2. Serverda tegni almashtiring va qo‘llang:

```bash
cd ~/k3s/siptrunk
N=12    # Actions dagi yangi raqam

# Laravel (laravel, listener va reverb bir xil rasm)
sed -i "s#laravelsip13:v1\.0\.[0-9]*#laravelsip13:v1.0.$N#" laravel/*.yaml
kubectl apply -f laravel/

# Vue
sed -i "s#vuesip:v1\.0\.[0-9]*#vuesip:v1.0.$N#" vue/vue-deployment.yaml
kubectl apply -f vue/

kubectl -n avtosip get pods
```

Laravel va Vue repozitoriyalarining yig‘ish raqamlari alohida, shuning uchun `N` ikkalasida har xil bo‘lishi mumkin. Har biri uchun o‘z raqamini yozing.

Teg **har safar yangi bo‘lishi shart**, chunki `imagePullPolicy: IfNotPresent` eski rasmni qayta ishlatadi.

ConfigMap o‘zgarsa podlar uni o‘zi o‘qimaydi:

```bash
kubectl -n avtosip rollout restart deploy/laravel deploy/laravel-listener deploy/reverb
```

Migratsiya o‘zgargan bo‘lsa: `kubectl -n avtosip exec deploy/laravel -- php artisan migrate --force`.

---

## 10. Muammolar

| Belgi | Sabab va yechim |
|---|---|
| `ErrImagePull` / `ImagePullBackOff` | Rasm private yoki teg xato → 4.4 bo‘lim |
| Pod `ContainerCreating` da qotgan, `hostPath ... not exist` | 2.2 dagi papkalar yaratilmagan |
| `CreateContainerConfigError` | `laravel-secret` yo‘q yoki kalit yetishmaydi → `kubectl -n avtosip describe pod ...` |
| `reverb` `CrashLoopBackOff` | `pcntl` rasmda yo‘q (Dockerfile) yoki Reverb env da `DB_PASSWORD`/`REVERB_*` yo‘q |
| Listener logida AMI ulanmayapti / `Authentication failed` | `ASTERISK_AMI_HOST` xato, `manager.conf` paroli Secret bilan bir xil emas, `permit 10.42.0.0` yo‘q yoki ufw to‘sgan |
| Qo‘ng‘iroq bordi, **1 soniyada uzildi** | Playback yo‘li (2.6) yoki audio fayl yo‘q: `ls /var/lib/asterisk/sounds/campaign` |
| Qo‘ng‘iroq bor, **ovoz yo‘q** | RTP yopiq (UDP 10000–20000, ufw va router), NAT sozlamalari (8-bo‘lim) |
| `SIP/2.0 401/403` | Provayder login/parol yoki IP ruxsati noto‘g‘ri |
| `Failed to authenticate` | Trunk login/parol provayderdagi bilan bir xil emas. Provayder IP bo‘yicha ishlasa, login/parol maydonlarini **bo‘sh** qoldiring |
| Provayderdan `INVITE` keladi, logda `No matching endpoint found` | IP-trunkda `identify` yo‘q. `sudo asterisk -rx "pjsip show identifies"`; chiqmasa, veb da trunkni qayta saqlang (8.2) |
| Provayder SIP serveriga yetib bo‘lmaydi (`ip neigh` da `FAILED`, ping yo‘q) | Marshrut, VLAN yoki MAC cheklovi (8.1) |
| Veb provayder tarmog‘idagi IP orqali ham ochiladi | 7.2 dagi `ufw route insert 1 deny in on PROV_IF` qoidasi yo‘q |
| Windows dan `http://IP/` ochilmaydi (VirtualBox) | Boshqaruv adapteri **Internal Network** emas, **Host-only** bo‘lishi kerak (8.1) |
| Asterisk logida `OPTIONS ... No matching endpoint` | Zararsiz, FreePBX holatni tekshiryapti |
| `pjsip show transports` bo‘sh / 5060 band | `sudo ss -lunp \| grep 5060`. Boshqa jarayon band qilgan bo‘lsa, `/etc/asterisk/modules.conf` ga `noload = chan_sip.so` qo‘shing |
| Veb ochiladi, jonli yangilanish yo‘q | `kubectl -n avtosip logs deploy/reverb`, ingress da `/app` borligini tekshiring |
| `migrate` da `Connection refused` | MySQL hali tayyor emas: `kubectl -n avtosip rollout status deploy/mysql` |

Foydali buyruqlar:

```bash
kubectl -n avtosip get pods
kubectl -n avtosip logs deploy/laravel --tail=50
kubectl -n avtosip logs deploy/laravel-listener -f
kubectl -n avtosip describe pod <pod-nomi>
sudo asterisk -rvvv
sudo ufw status verbose
```
