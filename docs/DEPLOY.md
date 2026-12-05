# النشر

```
طلب دمج ← CI على الطلب (PHP · JS · TypeScript · Pint · البناء) ← إثبات الشجرة المختبَرة
   ← دمج في main ← Main Gate: شجرة main هي ما اجتاز CI الطلب؟
   ← Deploy Main: GitHub Actions يدخل الخادم بـ SSH ويشغّل scripts/deploy.sh
   ← فحص الموقع من الخارج ← الوسم vX.N على ما نُشر فعلًا
```

الدمج في `main` هو النشر. بعد الدمج يصبح الإصدار حيًّا خلال دقائق، دون أي خطوة أخرى. سجل كل نشر كاملًا في GitHub ← Actions ← «Deploy Main».

## الخطوات بالترتيب

1. **CI على طلب الدمج** (`.github/workflows/ci.yml`):
   - الاختبارات كلها: PHP على PostgreSQL، وJS، وTypeScript، وPint، والبناء.
   - تعمل معًا: الواجهة في وظيفة، واختبارات PHP مقسّمة على 6 أجهزة (`scripts/ci-shard.php`، كل ملف في جزء واحد فقط،
     موزّعة بأوقاتها في `tests/ci-timings.json`). دفعٌ جديد إلى الطلب نفسه يلغي التشغيل الذي صار بلا فائدة.
   - في آخرها `pr-proof`، وهو إثبات الشجرة التي نجحت.
   - لا تُعاد الاختبارات على `main` بعد الدمج.
2. **Main Gate** (`.github/workflows/main-gate.yml`) عند كل دفع إلى `main`:
   - يثبت أن شجرة `main` هي نفس الشجرة التي اختُبرت في الطلب.
   - يفشل في حالتين: دفع مباشر بلا طلب، أو دمج تحرّك قبله `main` فصار المزيج غير مختبَر.
   - إن دُمجت عدة طلبات متتالية فلم يُنشر آخرها (`main moved before the merge`): افتحي طلبًا صغيرًا من `main` كما هو (ملاحظة في التوثيق مثلًا). يختبر CI المزيج كله، وعند دمجه تمر البوابة ويُنشر كل ما سبقه معًا. وادمجي الطلبات واحدًا بعد آخر، بعد أن يعيد كلٌّ CI على `main` الجديد. ولا تدمجي طلبًا قبل أن ينتهي CI عليه بنجاح (ومنه «إثبات الشجرة المختبَرة»): الدمج أثناء الاختبار يحرّك `main` فلا يُنشر.
   - **الدمج من جلسات Claude دائمًا بـ `scripts/merge-pr.sh <N>`**: قفل دمج واحد على الجهاز فلا تدمج جلستان معًا، ويحدّث الطلب من `main`
     إن تحرّك، وينتظر CI، ويدمج الرأس المختبَر فقط ما دام `main` هو ما اختُبر، ثم يتابع البوابة والنشر.
3. **Deploy Main** (`.github/workflows/deploy-main.yml`):
   - يبدأ بعد نجاح البوابة، أو يدويًا من Actions ← «Deploy Main» ← Run workflow.
   - يتأكد أن رأس `main` هو ما أثبتته البوابة.
   - يدخل الخادم بـ SSH بمفتاح من GitHub Secrets، بحساب `deploy` لا root.
   - المفتاح مقيَّد بـ `command=`، فلا يشغّل إلا سكربت النشر.
4. **`scripts/deploy.sh` على الخادم**، في مجلد العمل الواحد `/var/www/alopera-gym/app`:
   1. قبل السحب، فحص الترحيلات الجديدة في `main` (`scripts/migration-risk.php`):
      - ما يحذف أو يعيد تسمية جدول أو عمود، أو يحذف مفتاحًا أو فهرسًا أو قيدًا، أو يغيّر نوع عمود، أو يحذف صفوفًا (ومنه SQL في أي نص داخل `up()`)، يوقف النشر هنا **قبل أن يتغير شيء على الخادم**.
      - إلا إذا حمل الترحيل العلامة `@deploy-destructive-reviewed`، فيراها صاحب النظام في طلب الدمج قبل الموافقة.
      - الإضافة فقط (جداول وأعمدة وفهارس جديدة) تمر دون توقف.
      - إعادة كتابة صفوف موجودة (`update()` أو `UPDATE … SET`) لا توقف النشر، لكنها تظهر تحذيرًا في تشغيل Deploy Main: هكذا تُملأ الأعمدة الجديدة وتُمنح الصلاحيات (ثلث الترحيلات حتى الآن).
      - تُفحص الترحيلات الجديدة منذ آخر Commit نُفذت ترحيلاته كلها (`MIGRATED.txt`)، لا منذ الكود الحالي على الخادم: نشرٌ سحب ثم فشل قبل الترحيل لا يجعل النشر التالي يتجاوز الفحص.
   2. سحب `main` (`git pull --ff-only`).
   3. اعتماديات Composer للإنتاج.
   4. بناء الواجهة على الخادم في مجلد جانبي، ثم تبديلها بالقديمة.
   5. الترحيلات، **بلا نسخة احتياطية قبلها**.
   6. الكاش: config، route، view، event.
   7. إعادة تحميل PHP-FPM، وإعادة تشغيل عامل الطوابير.
   8. فحص الجاهزية `platform:preflight`: يبلّغ عن الموانع ولا يوقف النشر، ويظهر فشله تنبيهًا (warning) في تشغيل Deploy Main.
   9. الموقع يجب أن يجيب 200، وإلا يتوقف مع تعليمات الرجوع.
   10. السطر الأخير: «تمّ: <من> → <إلى> (<الإصدار>)».
5. **بعد النشر في Actions:**
   - فحص من الخارج بعنوان الخادم: `aloperagym.om/up`، و`aloperagym.om/`، و`app.aloperagym.om/up`، و`app.aloperagym.om/login`. الصفحة الرئيسية للموقع تقرأ قاعدة البيانات.
   - مطابقة الـCommit الذي يعمل على الخادم مع ما أثبتته البوابة.
6. **الوسم:**
   - يوضع بعد نجاح النشر والفحص فقط، على ما يعمل فعلًا.
   - الترقيم: `v0.24` ثم `v0.25` وهكذا، رقم واحد لكل نشر.
   - نشر ثانٍ للـCommit نفسه لا يصنع رقمًا جديدًا.

## الرجوع (يدويًا)

لا رجوع تلقائي. إذا فشل فحص الموقع يتوقف النشر ويطبع أمر الرجوع. الـCommit السابق محفوظ في `shared/deploy-state/ROLLBACK.txt`.

```bash
sudo -u deploy bash /var/www/alopera-gym/app/scripts/rollback-code.sh <commit>
```

- الرجوع للكود فقط، وقاعدة البيانات لا تُمَس.
- إن كانت بين الإصدارين ترحيلات يتوقف الرجوع، إلا إذا سمّيتها في `ALLOW_MIGRATIONS` بعد التأكد أنها إضافية فقط.
- بعده أرجِع التغيير في `main` نفسه (Revert في GitHub)، وإلا أعاد النشر التالي الكود نفسه.

### الرجوع إلى إصدار لا يعرف أرشيف الصيغة 2 (حتى v0.118، أي قبل دمج PR #186)

كل أرشيف ينشئه الكود الجديد بالصيغة 2، ومعه ملفات واتساب. أما الكود القديم فلا يعرف إلا الصيغة 1.

**ماذا يفعل الكود القديم بأرشيف الصيغة 2:**
- يرفضه قبل أن يغيّر أي شيء، برسالة «ملف النسخة الاحتياطية غير صالح أو بإصدار غير مدعوم».
- مُختبَر بتشغيل كود `901b468` على أرشيف صيغة 2: لم يتغير صف ولا ملف.
- **الرفض الآمن لا يعني أن الاستعادة ممكنة.** بعد الرجوع لا يمكن استعادة أي أرشيف صيغة 2 من اللوحة ولا من الكود. إن كانت كل الأرشيفات الأربعة عشر بالصيغة 2، فلا توجد نسخة يستطيع الكود القديم استعادتها.

**قبل الرجوع:**
1. افحص صيغة أحدث أرشيف لكل نادٍ، للقراءة فقط:
   ```bash
   unzip -p <archive>.zip manifest.json | grep '"format"'
   ```
2. إن احتجت استعادة أرشيف صيغة 2، فاستعده **قبل** الرجوع، والكود الجديد ما زال يعمل.
3. وإن ظهرت الحاجة بعد الرجوع، فأعد نشر الإصدار الذي يعرف الصيغة 2، ثم استعد، ثم ارجع من جديد إن لزم.
   - لا تعدّل `manifest.json` يدويًا إلى `"format": 1`. سيرفض الكود القديم الأرشيف كله رغم ذلك، لأن ملفات `files/private/whatsapp/` تقع خارج `tenants/{id}`. وحذف تلك الملفات من الأرشيف يُضيع ملفات المحادثات ويكسر مطابقته لبيانه.
4. احتفظ خارج الخادم بنسخة من أحدث أرشيف سليم لكل نادٍ قبل الرجوع. تذكير: النسخ خارج الخادم غير مفعّل اليوم (`docs/OFFSITE_BACKUP_PLAN.md`).

**بعد الرجوع:**
- الكود القديم يكتب كل ليلة أرشيفات بالصيغة 1، بلا ملفات واتساب، ويحذف الأقدم بعد أربعة عشر. فأرشيفات الصيغة 2 تختفي واحدًا كل ليلة خلال أسبوعين.
- مجلد `incomplete/` لا يقرؤه الكود القديم ولا يحذفه.
- تنبيه النسخ في اللوحة يختفي، لأن الكود القديم لا يعرفه.

## الإعداد على الخادم (مرة واحدة، بحساب root)

```bash
# 1) ذاكرة إضافية لبناء الواجهة على خادم 1 جيجا
fallocate -l 2G /swapfile && chmod 600 /swapfile && mkswap /swapfile && swapon /swapfile
echo '/swapfile none swap sw 0 0' >> /etc/fstab
node -v && npm -v                       # Node 22 مطلوب لبناء الواجهة

# 2) إيقاف النظام القديم (مؤقّت كل دقيقتين)
systemctl disable --now alopera-auto-deploy.timer

# 3) مجلد العمل الواحد، يُبنى مرة ثم يشير إليه current (Nginx لا يتغيّر)
A=/var/www/alopera-gym
sudo -u deploy git clone https://github.com/abaadapp/alopera-gym.git $A/app
cd $A/app && sudo -u deploy ln -sfn $A/shared/.env .env
sudo -u deploy rm -rf storage && sudo -u deploy ln -sfn $A/shared/storage storage
sudo -u deploy composer install --no-dev --optimize-autoloader --no-interaction
sudo -u deploy npm ci && sudo -u deploy npm run build
sudo -u deploy php artisan storage:link
sudo -u deploy php artisan config:cache && sudo -u deploy php artisan route:cache && sudo -u deploy php artisan view:cache && sudo -u deploy php artisan event:cache
ln -sfn $A/app $A/current && systemctl reload php8.4-fpm && sudo -u deploy php $A/app/artisan queue:restart

# مجلد حالة النشر (ROLLBACK.txt وDEPLOYED.txt وMIGRATED.txt وسجلات الترحيل) يملكه deploy: النظام القديم كان ينشئه بحساب root
install -d -o deploy -g deploy $A/shared/deploy-state && chown -R deploy:deploy $A/shared/deploy-state

# 4) حساب deploy يعيد تحميل PHP-FPM وحده
echo 'deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.4-fpm' > /etc/sudoers.d/alopera-deploy
chmod 440 /etc/sudoers.d/alopera-deploy && visudo -c

# 5) مفتاح النشر: لا يشغّل إلا السكربت (المفتاح العام من صاحب المستودع)
install -d -m 700 -o deploy -g deploy /home/deploy/.ssh
echo 'command="/var/www/alopera-gym/app/scripts/deploy.sh",no-port-forwarding,no-X11-forwarding,no-agent-forwarding,no-pty <المفتاح العام>' >> /home/deploy/.ssh/authorized_keys
chown deploy:deploy /home/deploy/.ssh/authorized_keys && chmod 600 /home/deploy/.ssh/authorized_keys
```

وفي GitHub ← Settings ← Secrets ← Actions:
- `DEPLOY_SSH_KEY`: المفتاح الخاص المقابل.
- `DEPLOY_KNOWN_HOSTS`: ناتج `ssh-keyscan 165.245.218.225`.

مجلدات `releases/` القديمة تبقى كما هي للرجوع إليها عند الحاجة، ولا يستخدمها النشر الجديد.

## المتابعة

| أين | ماذا |
|---|---|
| GitHub ← Actions ← Main Gate | سبب نشر الدمج أو عدم نشره (مثل دفع مباشر، أو تحرّك main قبل الدمج) |
| GitHub ← Actions ← Deploy Main | سجل كل نشر، وفحص الموقع، والوسم |
| `shared/deploy-state/DEPLOYED.txt` | الإصدار والـCommit والوقت على الخادم |
| `shared/deploy-state/MIGRATED.txt` | آخر Commit نُفذت ترحيلاته كلها: منه يبدأ فحص الترحيلات في النشر التالي |
| `shared/deploy-state/ROLLBACK.txt` | الـCommit السابق وأمر الرجوع |
| `shared/deploy-state/migrate-*.log` | ناتج كل ترحيل |

## سجل التطبيق (`shared/storage/logs/laravel.log`)

يكتب فيه مستخدمان: PHP-FPM (`www-data`)، والجدولة وعامل الطوابير والنشر (`deploy`، وهو عضو في مجموعة `www-data`).

- **الصلاحية:** قنوات الملفات في `config/logging.php` تجعل كل ملف سجل `0660`، أيًا كان منشئه، ومن ذلك root حين يشغّل `php artisan`، وملف كل يوم جديد. ويعيد مالك الملف ضبطها إلى `0660` كلما فتحه.
- **المجموعة:** المجلد `logs/` من مجموعة `www-data` مع setgid، فيأخذ كل ملف جديد مجموعة `www-data`.
- **لا يقرأ السجل أحد غير المستخدمين:** لا تُفتح صلاحية القراءة أو الكتابة لباقي المستخدمين، ولا تُستخدم 777.
- **logrotate:** لا يوجد على الخادم لهذا الملف. إن أُضيف يومًا:
  - فليكن مع `su www-data www-data`.
  - وإما `create 0660 www-data www-data` وإما `copytruncate`.
  - لا تستخدم `create 0644`، ولا ملكية root، فلا يستطيع الاثنان الكتابة في الملف الجديد عندها.
- **قناة الطوارئ:** Laravel يستخدم `emergency` حين يتعذر إنشاء قناة. لا تأخذ صلاحية، فإذا أنشأت الملف أخذ umask منشئه. أول سطر عادي يكتبه مالك الملف بعدها يعيده `0660`.
- **عند الشك:**
  ```bash
  ls -l shared/storage/logs/laravel.log
  ```
  المتوقع `-rw-rw---- … www-data`. وللتأكد من كتابة كل مستخدم:
  ```bash
  sudo -u deploy test -w …/laravel.log
  ```
