-- MateoApp Catálogo: impide que dos registros escolares señalen la misma BD.
-- Aplicar una sola vez, después de respaldo y comprobación de duplicados.
-- No contiene datos ni cambia la BD seleccionada.

ALTER TABLE school_databases
    ADD CONSTRAINT school_databases_database_name_unique UNIQUE (database_name);
