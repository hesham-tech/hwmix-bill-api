# تبعيات الأصول وأمان البناء

المشروع يحتاج Node20.19+ أو22.12+ وفق engines وVite7؛ تبعيات npm هنا لأصول Laravel والتطوير وليست تبعيات خادم PHP. يعمل Vite7.3.8 مع laravel-vite-plugin2.1.0، ويحتفظ build.target الصريح بخط متصفحات Vite5 بدل تغييره ضمن ترقية الأمان.

يستعمل lock المراجع المعلنة، ويختبر التثبيت المستقل والبناء دون إقلاع التطبيق:

```sh
npm ci --ignore-scripts --no-audit --no-fund
npm run test:dependencies
npm run build
php tools/testing/verify-vite-manifest.php
npm audit --package-lock-only --ignore-scripts
```

تراجع scripts أي حزمة جديدة قبل السماح بها. esbuild يستعمل الحزمة الاختيارية المطابقة للمنصة؛ لا يهمل optional dependencies. اختبار manifest يقرأ الملف الناتج عبر Illuminate Foundation Vite دون .env أو providers أو DB. المخرجات public/build وnode_modules ليست ملفات مصدر لهذه المهمة ولا تضاف إلى Git.

الاختبارات تستعمل HTTP وVite على loopback بملفات مؤقتة مصطنعة، وتتحقق من FormData وحدود الرد وحذف Authorization/Cookie عند التحويل إلى origin آخر، وحجب الملفات الخارجية و.env ومتغيرات query، وعدم تسريب previous source maps. اختبار concurrently يبدأ ويوقف عملياته المصطنعة فقط؛ لا يشغل composer dev أو Laravel Queue أو خدمات فعلية. لا تمرر بيانات API إلى command strings.

البث الفعلي في resources/js/echo.js يستعمل Reverb/Pusher. Echo2.6.3 يعلن Socket.IO كـpeer اختياري؛ أزيلت شجرته غير المستخدمة بإعادة حل الأب عبر npm، دون overrides أو تبديل بروتوكول البث. اختبار العميل المصطنع يثبت أسماء private channels وبيانات auth والأحداث واستدعاءات disconnect/connect؛ لا يثبت مصادقة خادم بث أو reconnect شبكي فعلي.

تنبيهات npm مرتبطة بالشجرة وقاعدة التنبيهات وقت الفحص. غياب التنبيه ليس ضمانًا عامًا للأمان، وظهور تنبيه Node لا يثبت مسار استغلال في PHP أو bundle المتصفح. manifest الوحدات المستقلة في Modules/*/package.json قوالب ذات إعدادات قديمة وليست workspaces في root lock؛ لم تثبت/تحدث استقلاليًا بهذه المهمة، ويلزم تدقيق منفصل قبل استعمالها للبناء المستقل.

التراجع يكون إلى package.json وlock وVite config متوافقة معًا ثم npm ci وبناء محلي مستقل؛ لا تخلط node_modules بين إصدارات lock. الرجوع إلى نسخ متأثرة يعيد المخاطر الموثقة، ولا يصح وصفه بأنه إصلاح أمني. لا تغيير DB أو API ولا عمل سيرفر ضمن هذه التعليمات.

المراجع الرسمية: [ترقية Vite7 ومتطلبات Node](https://v7.vite.dev/guide/migration.html)، [خط متصفحات Vite5](https://github.com/vitejs/vite/blob/v5.4.11/packages/vite/src/node/constants.ts)، [Axios absolute URL advisory](https://github.com/axios/axios/security/advisories/GHSA-jr5f-v2jv-69x6)، [PostCSS previous map advisory](https://github.com/postcss/postcss/security/advisories/GHSA-fxqj-rqcc-2cmp)، [shell-quote advisory](https://github.com/ljharb/shell-quote/security/advisories/GHSA-395f-4hp3-45gv)، [Echo2.6.3](https://github.com/laravel/echo/releases/tag/v2.6.3).


## تحديث المرحلة15 —2026-12-05

راجع docs/RELEASE_SAFETY.md للحالة الحالية. في الواجهة أزيل اعتماد iconify/tools غير المستخدم، وصار onnxruntime-web1.21.0 صريحًا. يبقى تنبيهZod الحالي بقرار وصول ضيق مؤرخ ومختبر في docs/NPM_AUDIT_DECISIONS.md، ولا يصنف audit كأنه صفر. لا تمديد آلي للاستثناء ولا تجاهل لحزم كاملة. في الباك إند لا استثناءaudit، وComposer وnpm بلا تنبيهات عند الفحص النهائي.
