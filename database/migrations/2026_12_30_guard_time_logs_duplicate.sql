CREATE OR REPLACE FUNCTION public.fn_guard_time_logs_duplicate()
RETURNS trigger
LANGUAGE plpgsql
AS $$
DECLARE
    v_last record;
    v_new_type text := lower(trim(coalesce(NEW.log_type, '')));
    v_new_status text := lower(trim(coalesce(NEW.status, '')));
    v_new_source text := lower(trim(coalesce(NEW.source, '')));
BEGIN
    IF v_new_status IN ('cancelled', 'canceled', 'rejected', 'void') THEN
        RETURN NEW;
    END IF;

    IF v_new_source IN ('etl_backup', 'import') THEN
        RETURN NEW;
    END IF;

    PERFORM pg_advisory_xact_lock(
        hashtext(NEW.organization_id::text || ':' || NEW.employee_id::text)
    );

    SELECT log_type, logged_at, status
      INTO v_last
      FROM public.time_logs
     WHERE organization_id = NEW.organization_id
       AND employee_id = NEW.employee_id
       AND lower(coalesce(status, '')) NOT IN ('cancelled', 'canceled', 'rejected', 'void')
     ORDER BY logged_at DESC, created_at DESC
     LIMIT 1;

    IF FOUND THEN
        IF lower(trim(coalesce(v_last.log_type, ''))) = v_new_type THEN
            RAISE EXCEPTION 'DUPLICATE_TIME_LOG_TYPE: % already recorded as latest log', NEW.log_type
                USING ERRCODE = '23505';
        END IF;

        IF EXTRACT(EPOCH FROM (NEW.logged_at - v_last.logged_at)) < 60 THEN
            RAISE EXCEPTION 'TIME_LOG_COOLDOWN: too soon after previous punch'
                USING ERRCODE = 'P0001';
        END IF;
    END IF;

    RETURN NEW;
END;
$$;

DROP TRIGGER IF EXISTS trg_guard_time_logs_duplicate ON public.time_logs;

CREATE TRIGGER trg_guard_time_logs_duplicate
BEFORE INSERT ON public.time_logs
FOR EACH ROW
EXECUTE FUNCTION public.fn_guard_time_logs_duplicate();