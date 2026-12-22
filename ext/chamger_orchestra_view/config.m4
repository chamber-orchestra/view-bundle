PHP_ARG_ENABLE([chamger_orchestra_view],
  [whether to build the Chamber Orchestra view binding accelerator],
  [AS_HELP_STRING([--enable-chamger_orchestra_view], [Build chamger_orchestra_view])],
  [no])

if test "$PHP_CHAMGER_ORCHESTRA_VIEW" != "no"; then
  PHP_NEW_EXTENSION([chamger_orchestra_view], [chamger_orchestra_view.c collection.c projection.c fused.c rows.c], [$ext_shared])
fi
