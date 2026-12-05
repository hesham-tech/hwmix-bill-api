# بوابات الإصدار والتراجع

المرجع: المرحلة15، 2026-12-05. هذه الوثيقة تصف المصدر؛ لا تثبت تنفيذ GitHub Actions أو نشره.

## البوابة

تستخدم ملفات نشر الإنتاج والاختبار القديم وstaging فحصًا محليًا مشتركًا في `backend-release-checks.yml` عبر `needs`. لا تمرر له أسرار النشر ولا environment؛ فشل job اختبارات أو تدقيق يمنع job النشر التابع. مراجع Actions مثبتة إلى SHA؛ التحديث يراجع صراحة. لا يلغي push جديد نشرًا جارياً في ملفي الإنتاج/الاختبار القديم.

الأوامر الأساسية: Composer install من lock مع `--no-scripts`، فحص صياغة PHP، مجموعة اختبارات المجال المعزولة، canary عزل التطبيق، اكتشاف الموديولات، واختبار switch/rollback بملفات مصطنعة. تدقيق Composer مستقل عن job الاختبارات، وnpm audit يرفض High/Critical. الخطأ الشبكي في audit يفشل البوابة؛ لا يحول إلى نجاح.

كان خط الأساس24تنبيهًا في4حزم. بعد التحديث المتوافق إلىLaravel12.75.0 وحزمSymfony7.4 المصححة وتبعياتها اللازمة أصبح Composer audit --locked بلا تنبيهات؛ لا استثناء PHP. تغير31إصدارًا داخل العائلات المدعومة، دون تشغيل Composer application scripts أثناء التحديث. أعيدت الاختبارات وفحوص المحرك بعد التحديث. npm الخاص بالباك إند بلا تنبيهات أيضًا.

## عزل اختبارات التطبيق

`Tests\TestCase` ينشئ runtime عشوائيًا مملوكًا داخل مجلد النظام المؤقت، يتجاهل .env الحقيقي وملفات config/packages/services/routes cache المعتادة، ويقصر اتصالات DB على SQLite `:memory:` مع foreign keys مفعلة. mail/queue fakes ومنع HTTP غير المحاكى تركب قبل إقلاع providers؛ ملفات الاختبار وviews/cache تذهب إلى runtime. تنظف الملفات المؤقتة عند انتهاء العملية بعد التحقق من المسار وعدم اتباع الروابط.

اختبار mail transport يفك fake داخل حالته فقط لاختبار transport=array. واختبار النشاط القانوني يسمح بـLogActivityJob المحلي فقط بعد إنشاء fixtures صالحة. دالة CONCAT في SQLite محاكاة scalar محدودة لتشغيل استعلام MySQL في اختبار الوسائط؛ لا تعادل محرك MySQL أو أقفاله أو أداءه. لا تدّع نجاح تكامل MySQL من هذه الاختبارات. توجد configs منفصلة pure وapplication integration، وتبقى مجموعة domain/harness المستقلة عن boot في CI. تستبعد المجموعة الافتراضية اختباري MySQL opt-in القديمين. mapping Modules الحالي يكفي بعد تصحيح case namespaces إلى مساراتها الفعلية، دون autoload-dev مكرر.

نجح محليًا MariaDB11.8.9 portable مطابق لنسخة engine المقروءة من الإنتاج، داخل loopback ببيانات جديدة بلا خدمة Windows:297migration و194جدولًا؛ ثم5اختبارات import concurrency/41assertions. قواعد الفحص أزيلت وأوقف process؛ مجلد البيانات المحلي بقي artifact متوقفًا لأن المراجعة التلقائية رفضت أمر تنظيفه. نسخة Windows لا تثبت إعداد Linux أو بيانات الإنتاج التاريخية. أضيف CI service منفصل مطابق النسخة ومثبت digest، بلا أسرار أو DB بعيدة؛ لم تشغل Actions للتحقق من تشغيله. المصدر [official package index](https://dlm.mariadb.com/browse/mariadb_server/11.8.9/winx64-packages/)؛ SHA256 للـZIP830c46727d9278eae212ae3eca44eeb9e71b2a68704e95f344a64fba7b1963f5.

## التبديل في staging

`tools/deploy/staging.sh` يرفض الكتابة فوق release موجود، ويشترط رابط الويب المهيأ سابقًا وreleases داخل base الصحيح. ينفذ إعداد الإصدار قبل تبديل current. `switch-release.sh` يبدل الرابط بواسطة rename على نظام الملفات نفسه، ثم يتحقق من revision والصحة؛ الفشل يعيد الرابط السابق، والنجاح يحفظ previous. لا يعكس migrations ولا يحذف إصدارات.

لإعادة نفس commit بعد فشل الإعداد، يراجع المشغل release الفاشل ويتأكد أنه ليس current أو previous قبل أي تنظيف يدوي؛ السكربت لا يحذفه أو يعيد استخراجه تلقائيًا. rollback الكود مشروط بتوافق مخطط DB. الإصدارات التي تتطلب contract migration تحتاج معالجة مستقلة؛ لا يوجد وعد zero downtime عام.

الإنتاج والاختبار القديم ما زالا يستخدمان النقل الحالي إلى مجلد مباشر؛ لا يدعى اكتمال الإصدار الذري لهما. التحويل الأول يحتاج حصة حساب مؤكدة ونسخة احتياطية واختبار PHP الويب ونافذة تهيئة محددة. لا تستبدل مجلد موقع فعلي لمجرد وجود symlink ناجح في staging.

## SSH والعمال

كل SSH/SCP/Rsync يستخدم StrictHostKeyChecking=yes ومسار known_hosts صريحًا لكل environment. تنقل القيم من GitHub environment secrets، ولا تزرع نتيجة ssh-keyscan باعتبارها إثبات هوية مستقلًا. اختبر الرفض فعليًا ببصمة خاطئة في fixture مؤقت قبل المصادقة؛ يلزم مصدر إداري مستقل لإغلاق مراجعة البصمة.

الإنتاج المشاهد يستخدم sync؛ لا يوجد عامل دائم مطلوب لهذا الاتصال. الاختبار يستخدم database، ولم يثبت مدير يعيد تشغيل worker. لا يضاف `queue:restart` أو `horizon:terminate` وحده كحل؛ يجب إثبات الإعادة والنسخة التي التقطها العامل وحفظ signal cache المشترك. timeout=90 للـprivate import/export يساوي retry_after=90 المشاهد؛ يحل ذلك قبل تشغيل عامل جديد. لم تشغل jobs معلقة ولم تنشأ cron jobs أو خدمات.

المراجع الرسمية: [GitHub job dependencies](https://docs.github.com/en/actions/writing-workflows/workflow-syntax-for-github-actions#jobsjob_idneeds)، [Laravel workers/timeouts](https://laravel.com/php/docs/12.x/queues#job-expirations-and-timeouts)، [Laravel deployment](https://laravel.com/php/docs/12.x/deployment).
