-- Borra dos programas 2027 duplicados por un período mal cargado (pedido de
-- Secretaría, 2026-12-03), cada uno con su planificación y su informe:
--
--   1227  INTRODUCCION A LA MATEMATICA, FISICA Y QUIMICA (PEFB) 2CUAT -> queda 1230 (ANUAL)
--   1216  GESTION DE LOS SERVICIOS DE ENFERMERIA HOSPITALARIOS Y COMUNITARIOS I (LENB) 2CUAT -> queda 956 (ANUAL)
--
-- Se protege solo: si un programa no es el esperado, si no existe el que
-- queda, o si algo ya salió del estado docente, se publicó o se firmó, aborta
-- y no cambia nada. Antes de borrar copia las filas en
-- huayca.borrados_20261203_{programas,planificaciones,informes} y anota el
-- borrado en movimientos. Correr una sola vez, como postgres:
--
--   sudo -u postgres psql -d toba_3_4 -v ON_ERROR_STOP=1 -f borrar_duplicados_2027_20261203.sql

\set ON_ERROR_STOP on
SET client_encoding TO 'UTF8';
SET search_path TO huayca;
BEGIN;

CREATE TEMP TABLE borrar (id_programa int PRIMARY KEY, materia text, carrera text, periodo text, queda int);
INSERT INTO borrar VALUES
  (1227, 'INTRODUCCION A LA MATEMATICA, FISICA Y QUIMICA', 'PEFB', '2CUAT', 1230),
  (1216, 'GESTION DE LOS SERVICIOS DE ENFERMERIA HOSPITALARIOS Y COMUNITARIOS I', 'LENB', '2CUAT', 956);

-- Lo que hay, para ver antes de que cambie nada.
SELECT p.id_programa, m.nombre_materia, m.cod_carrera, p.periodo_dictado, trim(p.ano_academico) AS ano,
       p.apellido_resp, p.estado, p.publicado,
       (SELECT string_agg(pl.id_planificacion || ':' || pl.estado_planificacion, ', ') FROM planificaciones pl WHERE pl.id_prog_planif = p.id_programa) AS planif,
       (SELECT string_agg(i.id_informe || ':' || i.estado_informe || CASE WHEN i.publicado THEN ' publicado' ELSE '' END, ', ') FROM informes i WHERE i.id_prog_informe = p.id_programa) AS informe
FROM programas p JOIN materias m ON m.id_materia = p.id_materia_prog
WHERE p.id_programa IN (SELECT id_programa FROM borrar UNION SELECT queda FROM borrar)
ORDER BY p.id_programa;

DO $$
DECLARE b record; p record; n int;
BEGIN
  FOR b IN SELECT * FROM borrar LOOP
    SELECT pr.*, m.nombre_materia, trim(m.cod_carrera) AS carrera INTO p
      FROM programas pr JOIN materias m ON m.id_materia = pr.id_materia_prog WHERE pr.id_programa = b.id_programa;
    IF NOT FOUND THEN RAISE EXCEPTION 'No existe el programa %', b.id_programa; END IF;
    IF trim(p.ano_academico) <> '2027' OR p.nombre_materia <> b.materia OR p.carrera <> b.carrera
       OR trim(p.periodo_dictado) <> b.periodo THEN
      RAISE EXCEPTION 'El programa % no es el esperado (%, %, %, %)', b.id_programa, p.nombre_materia, p.carrera,
        p.periodo_dictado, p.ano_academico;
    END IF;
    IF p.estado <> 'docente' OR p.publicado THEN
      RAISE EXCEPTION 'El programa % está en estado % o publicado: no se borra', b.id_programa, p.estado;
    END IF;
    SELECT count(*) INTO n FROM programas q JOIN materias mq ON mq.id_materia = q.id_materia_prog
      WHERE q.id_programa = b.queda AND trim(q.ano_academico) = '2027' AND mq.nombre_materia = b.materia
        AND trim(mq.cod_carrera) = b.carrera;
    IF n <> 1 THEN RAISE EXCEPTION 'No está el programa que queda (%) para %', b.queda, b.materia; END IF;
    SELECT count(*) INTO n FROM planificaciones WHERE id_prog_planif = b.id_programa
      AND (estado_planificacion <> 'docente' OR firma_doc_planif IS NOT NULL OR firma_dto_planif IS NOT NULL
           OR firma_sac_planif IS NOT NULL);
    IF n > 0 THEN RAISE EXCEPTION 'La planificación del programa % ya salió de docente o está firmada', b.id_programa; END IF;
    SELECT count(*) INTO n FROM informes WHERE id_prog_informe = b.id_programa
      AND (estado_informe <> 'docente' OR publicado);
    IF n > 0 THEN RAISE EXCEPTION 'El informe del programa % ya salió de docente o está publicado', b.id_programa; END IF;
  END LOOP;
END $$;

-- Respaldo.
CREATE TABLE huayca.borrados_20261203_programas AS
  SELECT * FROM programas WHERE id_programa IN (SELECT id_programa FROM borrar);
CREATE TABLE huayca.borrados_20261203_planificaciones AS
  SELECT * FROM planificaciones WHERE id_prog_planif IN (SELECT id_programa FROM borrar);
CREATE TABLE huayca.borrados_20261203_informes AS
  SELECT * FROM informes WHERE id_prog_informe IN (SELECT id_programa FROM borrar);

-- El historial.
INSERT INTO movimientos (nombre_tabla, id_tabla, fecha_movimiento, tipo_movimiento, usuario_movimiento, observaciones, estado_mov)
SELECT 'programas', b.id_programa, now(), 'Borrado', 'Secretaría Académica',
       'Duplicado por un período mal cargado en Mocovi: queda el programa ' || b.queda
         || ' (respaldo en huayca.borrados_20261203_programas)', NULL
FROM borrar b;
INSERT INTO movimientos (nombre_tabla, id_tabla, fecha_movimiento, tipo_movimiento, usuario_movimiento, observaciones, estado_mov)
SELECT 'planificaciones', pl.id_planificacion, now(), 'Borrado', 'Secretaría Académica',
       'Con su programa ' || pl.id_prog_planif || ', duplicado (respaldo en huayca.borrados_20261203_planificaciones)', NULL
FROM planificaciones pl WHERE pl.id_prog_planif IN (SELECT id_programa FROM borrar);
INSERT INTO movimientos (nombre_tabla, id_tabla, fecha_movimiento, tipo_movimiento, usuario_movimiento, observaciones, estado_mov)
SELECT 'informes', i.id_informe, now(), 'Borrado', 'Secretaría Académica',
       'Con su programa ' || i.id_prog_informe || ', duplicado (respaldo en huayca.borrados_20261203_informes)', NULL
FROM informes i WHERE i.id_prog_informe IN (SELECT id_programa FROM borrar);

DELETE FROM informes WHERE id_prog_informe IN (SELECT id_programa FROM borrar);
DELETE FROM planificaciones WHERE id_prog_planif IN (SELECT id_programa FROM borrar);
DELETE FROM programas WHERE id_programa IN (SELECT id_programa FROM borrar);

-- Tienen que quedar los respaldos con 2 programas y nada de esos programas en las tablas.
DO $$
BEGIN
  IF (SELECT count(*) FROM huayca.borrados_20261203_programas) <> 2 THEN RAISE EXCEPTION 'El respaldo no tiene los 2 programas'; END IF;
  IF EXISTS (SELECT 1 FROM programas WHERE id_programa IN (1227, 1216))
     OR EXISTS (SELECT 1 FROM planificaciones WHERE id_prog_planif IN (1227, 1216))
     OR EXISTS (SELECT 1 FROM informes WHERE id_prog_informe IN (1227, 1216)) THEN
    RAISE EXCEPTION 'Quedó algo sin borrar';
  END IF;
END $$;

SELECT 'respaldados' AS que, (SELECT count(*) FROM huayca.borrados_20261203_programas) AS programas,
       (SELECT count(*) FROM huayca.borrados_20261203_planificaciones) AS planificaciones,
       (SELECT count(*) FROM huayca.borrados_20261203_informes) AS informes;

COMMIT;
