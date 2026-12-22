CREATE TABLE jobs
(
    id            SERIAL PRIMARY KEY,
    name          CHARACTER VARYING(255),
    url           CHARACTER VARYING(255),
    cron          CHARACTER VARYING(255),
    schema        CHARACTER VARYING(255),
    epsg          CHARACTER VARYING(255),
    type          CHARACTER VARYING(255),
    min           CHARACTER VARYING,
    hour          CHARACTER VARYING,
    dayofmonth    CHARACTER VARYING,
    month         CHARACTER VARYING,
    dayofweek     CHARACTER VARYING,
    encoding      CHARACTER VARYING(255),
    lastcheck     BOOLEAN,
    lasttimestamp TIMESTAMP WITH TIME ZONE,
    db            CHARACTER VARYING(255),
    extra         CHARACTER VARYING(255)
);
