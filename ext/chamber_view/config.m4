PHP_ARG_ENABLE([chamber_view],
  [whether to build the Chamber Orchestra view binding accelerator],
  [AS_HELP_STRING([--enable-chamber_view], [Build chamber_view])],
  [no])

if test "$PHP_CHAMBER_VIEW" != "no"; then
  PHP_NEW_EXTENSION([chamber_view], [chamber_view.c], [$ext_shared])
fi
