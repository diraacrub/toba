-- Lo que el Departamento de Estudiantes ya cargó en SIU Guaraní: qué docente
-- está en la comisión de qué materia, con qué rol, cada año. Lo marca desde
-- Gestión Académica (deptos, "Equipos para Guaraní") con POST /rest/guarani, y
-- deptos lo compara con el equipo vigente (los activos de
-- huayca.materias_equipo, que llegan en /rest/documentos como roles_vigentes):
--   - vigente y sin marcar: falta cargarlo;
--   - marcado y ya no vigente: hay que sacarlo de Guaraní.
--
-- Una comisión de Guaraní es la materia (cod_guarani) en una carrera y un plan
-- (las versiones del plan van juntas) en un período. Lo que cuenta de cada
-- docente es el legajo y el rol (Resp / Aux): un cambio de categoría no pide
-- tocar Guaraní.
--
-- Una fila no se borra: al desmarcarla (lo sacaron de Guaraní, o se marcó por
-- error) pasa a 'quitado', con la fecha y quién. Solo puede haber una fila
-- 'cargado' por comisión, legajo y rol.
--
-- Va en el esquema de negocio (huayca), no en el de la instancia de Toba:
-- "bin/toba proyecto regenerar" no lo toca. Se corre una vez por base:
--   psql ... -d toba_3_4 -f deploy/sql/guarani_carga.sql
CREATE TABLE IF NOT EXISTS huayca.guarani_carga (
	id_guarani_carga serial PRIMARY KEY,
	ano_academico   integer      NOT NULL,
	cod_guarani     varchar(50)  NOT NULL,   -- el código de la actividad SIU
	cod_carrera     varchar(50)  NOT NULL,
	plan_guarani    varchar(50)  NOT NULL,   -- el plan SIU ('00094'), sin la versión
	periodo         varchar(50)  NOT NULL,   -- el del programa: 1CUAT, 2CUAT, ANUAL...
	legajo          varchar(20)  NOT NULL,   -- sin ceros adelante
	rol             varchar(20)  NOT NULL,   -- Resp / Aux, como en Mocovi
	docente         varchar(255) NOT NULL DEFAULT '',   -- 'APELLIDO, NOMBRE', para mostrarlo cuando ya no está
	estado          varchar(10)  NOT NULL DEFAULT 'cargado' CHECK (estado IN ('cargado', 'quitado')),
	cargado         timestamp    NOT NULL DEFAULT now(),
	cargado_por     varchar(100),
	quitado         timestamp,
	quitado_por     varchar(100)
);
CREATE UNIQUE INDEX IF NOT EXISTS guarani_carga_cargado
	ON huayca.guarani_carga (ano_academico, cod_guarani, cod_carrera, plan_guarani, periodo, legajo, rol)
	WHERE estado = 'cargado';
CREATE INDEX IF NOT EXISTS guarani_carga_anio ON huayca.guarani_carga (ano_academico, estado);
COMMENT ON TABLE huayca.guarani_carga IS 'Docentes cargados en SIU Guarani por comision (materia, carrera, plan, periodo) y rol, marcados desde deptos (desde 2026-12-02)';
